<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventReview;
use App\Models\EventSurveyResponse;
use App\Models\Order;
use App\Services\AuditLogService;
use App\Services\EventManagementService;
use App\Services\Surveys\PostEventSurveyService;
use App\Support\DirectoryListing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Post-purchase event reviews. Customers with a settled order for the event may
 * leave one review (editable until the event starts is NOT enforced — a review
 * can be updated any time). Hosts moderate visibility from the event dashboard.
 */
class EventReviewController extends Controller
{
    /** Order statuses that count as a real purchase for review eligibility. */
    private const ELIGIBLE_ORDER_STATUSES = ['paid', 'partially_paid', 'confirmed', 'completed'];

    public function store(Request $request, string $event): RedirectResponse
    {
        $eventModel = Event::allTenants()->where('status', 'published')->findOrFail($event);
        $user = $request->user();
        // A directory listing is not run on EventBite, so nobody here attended it through us (decision 0015).
        if (DirectoryListing::is($eventModel)) {
            return redirect()->route('events.show', $eventModel->id)
                ->withErrors(['review' => 'Reviews open once the organizer runs this event on EventBite.']);
        }

        $data = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'title' => ['nullable', 'string', 'max:120'],
            'body' => ['nullable', 'string', 'max:2000'],
        ]);

        // Eligibility: a settled order for this event, placed by this account.
        $order = Order::allTenants()->where('event_id', $eventModel->id)
            ->where('user_id', $user->id)
            ->whereIn('status', self::ELIGIBLE_ORDER_STATUSES)
            ->latest('created_at')->first();

        if (! $order) {
            return redirect()->route('events.show', $eventModel->id)
                ->withErrors(['review' => 'You can review an event after purchasing a ticket or placing an order.']);
        }

        EventReview::updateOrCreate(
            ['event_id' => $eventModel->id, 'user_id' => $user->id],
            $data + ['order_id' => $order->id, 'is_visible' => true]
        );

        AuditLogService::log(
            action: 'event_review_submitted',
            targetEntity: 'event_reviews',
            targetId: (string) $eventModel->id,
            details: "User {$user->email} reviewed event {$eventModel->title} ({$data['rating']}/5).",
            actor: $user
        );

        return redirect()->route('events.show', $eventModel->id)->with('status', 'Thanks — your review was posted.');
    }

    /** Reviewer may edit or remove their own review. */
    public function destroy(Request $request, string $event): RedirectResponse
    {
        $review = EventReview::where('event_id', $event)->where('user_id', $request->user()->id)->firstOrFail();
        $review->delete();

        return redirect()->route('events.show', $event)->with('status', 'Your review was removed.');
    }

    /** Host moderation: list reviews for their event and toggle visibility. */
    public function hostIndex(Request $request, string $event): View
    {
        $eventModel = app(EventManagementService::class)->findEvent($request->user(), $event);

        $reviews = EventReview::where('event_id', $eventModel->id)
            ->with('user:id,name')
            ->latest('created_at')->paginate(25);

        $stats = [
            'count' => EventReview::where('event_id', $eventModel->id)->where('is_visible', true)->count(),
            'average' => round((float) EventReview::where('event_id', $eventModel->id)->where('is_visible', true)->avg('rating'), 1),
            'hidden' => EventReview::where('event_id', $eventModel->id)->where('is_visible', false)->count(),
        ];

        // Private post-event survey answers (NPS) sit beside the public reviews.
        $nps = PostEventSurveyService::summaryFor($eventModel);
        $surveyComments = EventSurveyResponse::where('event_id', $eventModel->id)->whereNotNull('comment')
            ->latest()->limit(20)->get(['score', 'comment', 'created_at']);

        return view('host.event-reviews', compact('eventModel', 'reviews', 'stats', 'nps', 'surveyComments'));
    }

    public function hostToggle(Request $request, string $event, EventReview $review): RedirectResponse
    {
        $eventModel = app(EventManagementService::class)->findEvent($request->user(), $event);
        abort_unless((string) $review->event_id === (string) $eventModel->id, 404);

        $review->is_visible = ! $review->is_visible;
        $review->save();

        AuditLogService::log(
            action: $review->is_visible ? 'event_review_restored' : 'event_review_hidden',
            targetEntity: 'event_reviews',
            targetId: (string) $review->id,
            details: "Review on {$eventModel->title} ".($review->is_visible ? 'restored' : 'hidden').' by host.',
            actor: $request->user()
        );

        return redirect()->route('host.events.reviews', $eventModel->id)->with('status', 'Review updated.');
    }
}
