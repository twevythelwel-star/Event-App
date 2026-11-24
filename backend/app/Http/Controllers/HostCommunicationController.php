<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventFeedPost;
use App\Models\NotificationLog;
use App\Models\Order;
use App\Services\EventManagementService;
use App\Services\Notifications\NotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
