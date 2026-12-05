<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventReview;
use App\Models\Organizer;
use App\Models\OrganizerFollow;
use App\Models\SavedEvent;
use App\Services\Checkout\ListingStock;
use App\Support\EventListing;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * Public organizer storefront: a shareable profile page with the organizer's
 * bio, social links, follower count, recent attendee reviews and upcoming
 * public events, plus follow and calendar-subscribe calls to action. Only
 * active organizers are visible — suspended or onboarding ones 404 like a
 * missing page.
 */
class OrganizerStorefrontController extends Controller
{
    public function show(Request $request, string $slug): View
    {
        $organizer = Organizer::where('slug', $slug)->where('status', 'active')->firstOrFail();

        $allPublished = Event::forOrganizer((string) $organizer->id)
            ->where('status', 'published')
            ->where('visibility', 'public')
            ->with('mediaItems')
            ->orderBy('event_date_iso')
            ->orderBy('starts_at')
            ->limit(48)
            ->get();

        [$pastEvents, $events] = $allPublished->partition(fn (Event $e) => EventListing::hasEnded($e));
        $events = $events->take(24)->values();
        $pastEvents = $pastEvents->sortByDesc('event_date_iso')->take(12)->values();

        $stock = ListingStock::forEvents($events, $request->user()?->id);
        $savedEventIds = $request->user()
            ? SavedEvent::where('user_id', $request->user()->id)->whereIn('event_id', $events->pluck('id'))->pluck('event_id')
            : collect();
        $following = $request->user()
            ? OrganizerFollow::where('user_id', $request->user()->id)->where('organizer_id', $organizer->id)->exists()
            : false;

        // Storefront reputation: visible reviews across this organizer's events.
        $reviewStats = EventReview::query()
            ->join('events', 'events.id', '=', 'event_reviews.event_id')
            ->where('events.organizer_id', $organizer->id)
            ->where('event_reviews.is_visible', true)
            ->selectRaw('COUNT(*) as review_count, AVG(event_reviews.rating) as average_rating')
            ->first();
        $reviews = EventReview::query()
            ->join('events', 'events.id', '=', 'event_reviews.event_id')
            ->join('users', 'users.id', '=', 'event_reviews.user_id')
            ->where('events.organizer_id', $organizer->id)
            ->where('event_reviews.is_visible', true)
            ->orderByDesc('event_reviews.created_at')
            ->limit(3)
            ->get([
                'event_reviews.rating', 'event_reviews.title', 'event_reviews.body',
                'event_reviews.created_at', 'events.title as event_title', 'users.name as reviewer_name',
            ]);

        return view('organizers.show', [
            'organizer' => $organizer,
            'events' => $events,
            'pastEvents' => $pastEvents,
            'stock' => $stock,
            'savedEventIds' => $savedEventIds,
            'following' => $following,
            'followersCount' => OrganizerFollow::where('organizer_id', $organizer->id)->count(),
            'reviewCount' => (int) ($reviewStats->review_count ?? 0),
            'averageRating' => $reviewStats?->average_rating !== null ? round((float) $reviewStats->average_rating, 1) : null,
            'reviews' => $reviews,
        ]);
    }
}
