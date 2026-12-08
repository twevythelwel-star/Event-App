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
 * branding, bio, verified status, social links, follower count, attendee
 * reviews with a rating breakdown, and upcoming and past public events, plus
 * follow/unfollow and calendar-subscribe calls to action. Only
 * active organizers are visible — suspended or onboarding ones 404 like a
 * missing page.
 */
class OrganizerStorefrontController extends Controller
{
    public function show(Request $request, string $slug): View
    {
        $organizer = Organizer::where('slug', $slug)->where('status', 'active')->firstOrFail();

        $published = fn () => Event::forOrganizer((string) $organizer->id)
            ->where('status', 'published')
            ->where('visibility', 'public')
            ->with('mediaItems');

        // Two queries so a long history never crowds upcoming events out. The date bounds are a
        // day wide to absorb event time zones; EventListing::hasEnded makes the final call.
        $events = $published()
            ->where(fn ($q) => $q->whereNull('event_date_iso')->orWhere('event_date_iso', '>=', now()->subDay()->toDateString()))
            ->orderByRaw('event_date_iso IS NULL')
            ->orderBy('event_date_iso')
            ->orderBy('starts_at')
            ->limit(30)
            ->get()
            ->reject(fn (Event $e) => EventListing::hasEnded($e))
            ->take(24)
            ->values();
        $pastEvents = $published()
            ->whereNotNull('event_date_iso')
            ->where('event_date_iso', '<=', now()->addDay()->toDateString())
            ->orderByDesc('event_date_iso')
            ->orderByDesc('starts_at')
            ->limit(18)
            ->get()
            ->filter(fn (Event $e) => EventListing::hasEnded($e))
            ->take(12)
            ->values();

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
            ->toBase()->first();
        $ratingCounts = EventReview::query()
            ->join('events', 'events.id', '=', 'event_reviews.event_id')
            ->where('events.organizer_id', $organizer->id)
            ->where('event_reviews.is_visible', true)
            ->groupBy('event_reviews.rating')
            ->selectRaw('event_reviews.rating as stars, COUNT(*) as total')
            ->pluck('total', 'stars');
        $ratingBreakdown = collect([5, 4, 3, 2, 1])->mapWithKeys(fn (int $stars) => [$stars => (int) ($ratingCounts[$stars] ?? 0)]);
        $reviews = EventReview::query()
            ->join('events', 'events.id', '=', 'event_reviews.event_id')
            ->join('users', 'users.id', '=', 'event_reviews.user_id')
            ->where('events.organizer_id', $organizer->id)
            ->where('event_reviews.is_visible', true)
            ->orderByDesc('event_reviews.created_at')
            ->limit(10)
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
            'ratingBreakdown' => $ratingBreakdown,
            'isVerified' => $organizer->isVerified(),
            'branding' => $organizer->publicBranding(),
        ]);
    }
}
