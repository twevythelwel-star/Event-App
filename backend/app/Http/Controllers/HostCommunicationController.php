<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventFeedPost;
use App\Models\EventInquiry;
use App\Models\NotificationLog;
use App\Models\Order;
use App\Services\AuditLogService;
use App\Services\EventManagementService;
use App\Services\Notifications\NotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Event Communication Center: the Live Event Feed plus host-to-attendee
 * announcements delivered over the existing email + SMS pipeline. Every
 * message goes through NotificationService's idempotent queue, so consent,
 * retries and audit history behave exactly like order notifications.
 */
class HostCommunicationController extends Controller
{
    /** Order states whose customers should hear event-day updates. */
    private const LIVE_STATUSES = ['awaiting_payment', 'payment_submitted', 'under_verification', 'partially_paid', 'paid', 'partially_refunded'];

    public function index(Request $request, string $event): View
    {
        $eventModel = $this->event($request, $event);

        return view('host.event-communication', [
            'event' => $eventModel,
            'posts' => EventFeedPost::where('event_id', $eventModel->id)->with('author:id,name')->orderByDesc('is_pinned')->latest()->limit(50)->get(),
            'inquiries' => EventInquiry::withoutGlobalScopes()
                ->where('event_id', $eventModel->id)
                ->latest()
                ->limit(50)
                ->get(),
            'openInquiryCount' => EventInquiry::withoutGlobalScopes()
                ->where('event_id', $eventModel->id)
                ->whereIn('status', ['sent', 'open'])
                ->count(),
            'notifications' => NotificationLog::withoutGlobalScopes()
                ->where('trigger', 'host_announcement')
                ->whereIn('order_id', Order::withoutGlobalScopes()->where('event_id', $eventModel->id)->select('id'))
                ->latest()->limit(30)->get(),
            'recipientCount' => Order::withoutGlobalScopes()->where('event_id', $eventModel->id)
                ->whereIn('status', self::LIVE_STATUSES)->count(),
        ]);
    }

    /** Publish to the Live Event Feed. Optionally push to attendees' email/SMS. */
    public function publish(Request $request, string $event): RedirectResponse
    {
        $eventModel = $this->event($request, $event);
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(EventFeedPost::KINDS))],
            'title' => ['required', 'string', 'max:140'],
            'body' => ['required', 'string', 'max:2000'],
            'is_pinned' => ['nullable', 'boolean'],
            'notify' => ['nullable', 'boolean'],
        ]);

        $post = DB::transaction(function () use ($eventModel, $data, $request) {
            $post = EventFeedPost::create([
                'organizer_id' => $eventModel->organizer_id,
                'event_id' => $eventModel->id,
                'kind' => $data['kind'],
                'title' => $data['title'],
                'body' => $data['body'],
                'is_pinned' => $request->boolean('is_pinned'),
                'created_by' => $request->user()->id,
            ]);

            if ($request->boolean('notify')) {
                $this->notifyBuyers($eventModel, $post);
            }

            return $post;
        });

        return back()->with('status', 'Published to the event feed'.($request->boolean('notify') ? ' and notifications queued.' : '.'));
    }

    /** Host-to-attendee announcement: queues email + SMS for every live order. */
    public function announce(Request $request, string $event): RedirectResponse
    {
        $eventModel = $this->event($request, $event);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:140'],
            'body' => ['required', 'string', 'max:2000'],
            'kind' => ['required', Rule::in(array_keys(EventFeedPost::KINDS))],
            'pin' => ['nullable', 'boolean'],
        ]);

        $post = EventFeedPost::create([
            'organizer_id' => $eventModel->organizer_id,
            'event_id' => $eventModel->id,
            'kind' => $data['kind'],
            'title' => $data['title'],
            'body' => $data['body'],
            'is_pinned' => $request->boolean('pin'),
            'created_by' => $request->user()->id,
        ]);

        $queued = $this->notifyBuyers($eventModel, $post);

        return back()->with('status', "Announcement sent — {$queued} notification".($queued === 1 ? '' : 's').' queued.');
    }

    public function removePost(Request $request, string $event, string $post): RedirectResponse
    {
        $eventModel = $this->event($request, $event);
        EventFeedPost::where('event_id', $eventModel->id)->findOrFail($post)->delete();

        return back()->with('status', 'Post removed.');
    }

    /** Email a reply directly to a prospective attendee inquiry and mark it replied. */
    public function replyInquiry(Request $request, string $event, string $inquiry): RedirectResponse
    {
        $eventModel = $this->event($request, $event);
        $inquiryModel = EventInquiry::withoutGlobalScopes()
            ->where('event_id', $eventModel->id)
            ->findOrFail($inquiry);

        $data = $request->validate([
            'reply_message' => ['required', 'string', 'min:3', 'max:3000'],
        ]);

        $replyBody = trim((string) $data['reply_message']);
        $replyFromName = (string) ($eventModel->organizer_name ?: $request->user()->name ?: 'Event Organizer');

        try {
            Mail::raw(
                "Hello {$inquiryModel->sender_name},\n\n{$replyBody}\n\n---\nRegarding your question on {$eventModel->title}: \"{$inquiryModel->subject}\"\n— {$replyFromName} via EventBite",
                function ($mail) use ($inquiryModel, $eventModel, $request, $replyFromName): void {
                    $mail->to($inquiryModel->sender_email, $inquiryModel->sender_name)
                        ->subject("Re: [EventBite] {$eventModel->title} — {$inquiryModel->subject}");
                    $replyTo = trim((string) ($eventModel->organizer_email ?: $request->user()->email));
                    if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
                        $mail->replyTo($replyTo, $replyFromName);
                    }
                }
            );
        } catch (\Throwable $e) {
            report($e);

            // Leave the inquiry open so it still shows as awaiting a reply.
            return back()->withInput()->with('error', 'Your reply could not be sent. Please try again in a moment.');
        }

        $inquiryModel->forceFill(['status' => 'replied'])->save();

        AuditLogService::log(
            action: 'event_inquiry_replied',
            targetEntity: 'event_inquiries',
            targetId: (string) $inquiryModel->id,
            details: "Host replied to pre-purchase inquiry '{$inquiryModel->subject}' for event {$eventModel->id}.",
            actor: $request->user(),
            organizerId: (string) $eventModel->organizer_id,
            eventId: (string) $eventModel->id,
        );

        return back()->with('status', "Reply sent to {$inquiryModel->sender_email}.");
    }

    /** Update an inquiry's status (replied, archived, sent) without sending an email. */
    public function updateInquiryStatus(Request $request, string $event, string $inquiry): RedirectResponse
    {
        $eventModel = $this->event($request, $event);
        $inquiryModel = EventInquiry::withoutGlobalScopes()
            ->where('event_id', $eventModel->id)
            ->findOrFail($inquiry);

        $data = $request->validate([
            'status' => ['required', Rule::in(['sent', 'replied', 'archived'])],
        ]);

        $inquiryModel->forceFill(['status' => (string) $data['status']])->save();

        return back()->with('status', 'Inquiry marked as '.$data['status'].'.');
    }

    /** Queue host_announcement for every order that should hear event-day news. */
    private function notifyBuyers(Event $event, EventFeedPost $post): int
    {
        $orders = Order::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->whereIn('status', self::LIVE_STATUSES)
            ->get();

        $service = app(NotificationService::class);
        $queued = 0;
        foreach ($orders as $order) {
            $created = $service->queueForOrder($order, 'host_announcement', [
                'title' => $post->title,
                'body' => $post->body,
            ], 'feed:'.$post->id);
            $queued += count($created);
        }

        return $queued;
    }

    private function event(Request $request, string $event): Event
    {
        return app(EventManagementService::class)->findEvent($request->user(), $event);
    }
}
