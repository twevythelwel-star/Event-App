<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventFeedPost;
use App\Models\EventInquiry;
use App\Models\NotificationLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\AuditLogService;
use App\Services\EventManagementService;
use App\Services\Notifications\NotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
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
                ->whereIn('trigger', ['host_announcement', 'host_appreciation'])
                ->whereIn('order_id', Order::withoutGlobalScopes()->where('event_id', $eventModel->id)->select('id'))
                ->latest()->limit(30)->get(),
            'recipientCount' => Order::withoutGlobalScopes()->where('event_id', $eventModel->id)
                ->whereIn('status', self::LIVE_STATUSES)->count(),
            'appreciationRecipients' => $this->eligibleOrdersQuery($eventModel)
                ->select('orders.*')
                ->selectRaw("exists(select 1 from order_items where order_items.order_id = orders.id and order_items.line_type = '".OrderItem::TICKET."') as has_ticket")
                ->selectRaw("exists(select 1 from order_items where order_items.order_id = orders.id and order_items.line_type in ('".OrderItem::ITEM."','".OrderItem::PACKAGE."','".OrderItem::COMPONENT."')) as has_food")
                ->latest()->limit(200)->get(),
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

    /**
     * Host Appreciation: a personalized thank-you to attendees. The audience is all eligible
     * orders, ticket purchasers, food purchasers, or individually picked orders; each message
     * goes through NotificationService's marketing-consent pipeline. "{name}" in the message
     * becomes the attendee's first name. Optionally also posts publicly to the event feed.
     */
    public function sendAppreciation(Request $request, string $event): RedirectResponse
    {
        $eventModel = $this->event($request, $event);
        $data = $request->validate([
            'body' => ['required', 'string', 'min:3', 'max:1000'],
            'audience' => ['required', Rule::in(['all', 'ticket_buyers', 'food_buyers', 'selected', 'none'])],
            'order_ids' => ['nullable', 'array', 'max:500'],
            'order_ids.*' => ['string', 'max:64'],
            'post_public' => ['nullable', 'boolean'],
        ], [
            'audience.required' => 'Choose who should receive the thank-you.',
        ]);

        $postPublic = $request->boolean('post_public');
        if ($data['audience'] === 'none' && ! $postPublic) {
            return back()->withInput()->with('error', 'Choose an audience or post the thank-you publicly.');
        }
        if ($data['audience'] === 'selected' && empty($data['order_ids'])) {
            return back()->withInput()->with('error', 'Pick at least one recipient, or choose a broader audience.');
        }

        $orders = $this->appreciationOrders($eventModel, (string) $data['audience'], $data['order_ids'] ?? [])->get();
        if ($data['audience'] === 'selected' && $orders->isEmpty()) {
            return back()->withInput()->with('error', 'None of the selected orders are eligible attendees of this event.');
        }

        $sender = (string) ($eventModel->organizer_name ?: $request->user()->name);
        $batch = 'appreciation:'.(string) Str::uuid();
        $service = app(NotificationService::class);
        $queued = 0;
        foreach ($orders as $order) {
            $queued += count($service->queueForOrder($order, 'host_appreciation', [
                'body' => $data['body'],
                'sender' => $sender,
            ], $batch));
        }

        if ($postPublic) {
            EventFeedPost::create([
                'organizer_id' => $eventModel->organizer_id,
                'event_id' => $eventModel->id,
                'kind' => 'appreciation',
                'title' => 'A thank-you from '.$sender,
                'body' => $data['body'],
                'created_by' => $request->user()->id,
            ]);
        }

        AuditLogService::log(
            action: 'host_appreciation_sent',
            targetEntity: 'events',
            targetId: (string) $eventModel->id,
            details: "Host thank-you sent to {$orders->count()} eligible attendee order(s) ({$data['audience']}"
                .($postPublic ? ', also posted publicly' : '')."). {$queued} notification(s) queued."
                ." Message: {$data['body']}",
            actor: $request->user(),
            organizerId: (string) $eventModel->organizer_id,
            eventId: (string) $eventModel->id,
        );

        $skipped = $orders->count() - $queued;
        $status = $queued > 0
            ? "Thank-you queued for {$queued} recipient contact(s) across {$orders->count()} order(s)."
            : 'No notifications were queued.';
        if ($skipped > 0) {
            $status .= " {$skipped} order(s) were skipped — guests and customers who opted out of news and promotions are never messaged.";
        }
        if ($postPublic) {
            $status .= ' Also posted publicly to the event feed.';
        }

        return back()->with('status', $status);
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

    /** Orders whose customers may receive host messages: live, non-failed purchases for this event. */
    private function eligibleOrdersQuery(Event $event)
    {
        return Order::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->whereIn('status', self::LIVE_STATUSES);
    }

    /**
     * Eligible orders narrowed to the chosen audience. "selected" intersects with the order ids the
     * host picked; anything outside this event's eligible orders is ignored.
     *
     * @param  array<int, string>  $orderIds
     */
    private function appreciationOrders(Event $event, string $audience, array $orderIds)
    {
        $query = $this->eligibleOrdersQuery($event);

        return match ($audience) {
            'ticket_buyers' => $query->whereHas('items', fn ($q) => $q->where('line_type', OrderItem::TICKET)),
            'food_buyers' => $query->whereHas('items', fn ($q) => $q->whereIn('line_type', [OrderItem::ITEM, OrderItem::PACKAGE, OrderItem::COMPONENT])),
            'selected' => $query->whereIn('id', $orderIds),
            default => $query,
        };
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
