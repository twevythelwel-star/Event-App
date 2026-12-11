<?php

declare(strict_types=1);

namespace App\Services\Discovery;

use App\Models\Event;
use App\Models\Order;
use App\Models\OrganizerFollow;
use App\Models\SavedEvent;
use App\Models\User;
use App\Support\EventListing;
use Illuminate\Support\Collection;

/**
 * "Recommended for you" for a signed-in attendee, from what they already did
 * here: organizers they follow, organizers they have bought tickets from, and
 * the kinds of events they booked or saved. Only upcoming public events that
 * match at least one signal are suggested; events they already booked or
 * saved are left out. Each suggestion carries a short reason to display.
 */
final class EventRecommendations
{
    private const FOLLOWED_ORGANIZER = 5;

    private const BOUGHT_FROM_ORGANIZER = 3;

    private const MATCHING_KIND = 2;

    /**
     * @param  list<string>  $excludeEventIds  Events already shown elsewhere (e.g. the user's booked events).
     * @return Collection<int, array{event: Event, reason: string}>
     */
    public function forUser(User $user, array $excludeEventIds = [], int $limit = 4): Collection
    {
        $followedOrganizerIds = OrganizerFollow::where('user_id', $user->id)->pluck('organizer_id')->map('strval')->all();

        $orderedEventIds = Order::withoutGlobalScopes()->where('user_id', $user->id)
            ->whereNotIn('status', ['cancelled', 'expired', 'rejected'])
            ->pluck('event_id')->map('strval')->unique()->all();
        $savedEventIds = SavedEvent::where('user_id', $user->id)->pluck('event_id')->map('strval')->all();

        $historyEvents = Event::allTenants()->whereIn('id', array_merge($orderedEventIds, $savedEventIds))
            ->get(['id', 'organizer_id', 'category', 'event_types']);
        $boughtFromOrganizerIds = $historyEvents->whereIn('id', $orderedEventIds)->pluck('organizer_id')->map('strval')->unique()->all();
        $likedKinds = $historyEvents->flatMap(fn (Event $event) => self::kindsOf($event))->unique()->values()->all();

        if ($followedOrganizerIds === [] && $boughtFromOrganizerIds === [] && $likedKinds === []) {
            return collect();
        }

        $skip = array_flip(array_map('strval', array_merge($excludeEventIds, $orderedEventIds, $savedEventIds)));

        return Event::allTenants()->with(['mediaItems', 'menuItems'])
            ->where('status', 'published')
            ->where('visibility', 'public')
            ->where(fn ($query) => $query->whereNull('event_date_iso')->orWhereDate('event_date_iso', '>=', now()->toDateString()))
            ->orderByRaw('event_date_iso IS NULL')->orderBy('event_date_iso')->orderBy('start_time')
            ->limit(300)
            ->get()
            ->reject(fn (Event $event) => isset($skip[(string) $event->id]) || EventListing::hasEnded($event))
            ->map(function (Event $event) use ($followedOrganizerIds, $boughtFromOrganizerIds, $likedKinds): ?array {
                $organizerId = (string) $event->organizer_id;
                $sharedKinds = array_values(array_intersect(self::kindsOf($event), $likedKinds));
                $score = (in_array($organizerId, $followedOrganizerIds, true) ? self::FOLLOWED_ORGANIZER : 0)
                    + (in_array($organizerId, $boughtFromOrganizerIds, true) ? self::BOUGHT_FROM_ORGANIZER : 0)
                    + self::MATCHING_KIND * count($sharedKinds);

                if ($score === 0) {
                    return null;
                }

                $reason = match (true) {
                    in_array($organizerId, $followedOrganizerIds, true) => 'From '.($event->organizer_name ?: 'an organizer').', who you follow',
                    in_array($organizerId, $boughtFromOrganizerIds, true) => 'From '.($event->organizer_name ?: 'an organizer').', whose events you have been to',
                    default => 'Because you like '.$sharedKinds[0],
                };

                return ['event' => $event, 'reason' => $reason, 'score' => $score];
            })
            ->filter()
            // Stable sort: highest score first, soonest first within a score (the query order).
            ->sortByDesc('score')
            ->take($limit)
            ->map(fn (array $match) => ['event' => $match['event'], 'reason' => $match['reason']])
            ->values();
    }

    /**
     * The kinds an event is filed under, normalized for matching.
     *
     * @return list<string>
     */
    private static function kindsOf(Event $event): array
    {
        return collect([$event->category])
            ->merge(is_array($event->event_types) ? $event->event_types : [])
            ->filter(fn ($kind) => is_string($kind) && trim($kind) !== '')
            ->map(fn (string $kind) => trim($kind))
            ->unique()
            ->values()
            ->all();
    }
}
