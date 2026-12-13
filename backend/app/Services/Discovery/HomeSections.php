<?php

declare(strict_types=1);

namespace App\Services\Discovery;

use App\Models\Event;
use App\Models\Order;
use App\Models\TargetMarket;
use App\Support\EventListing;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Homepage sections, built only from published, upcoming events in the database. A section with nothing in
 * it is left out rather than filled with placeholders. Each event's traditions are the ones its host chose
 * (config/traditions.php), or a suggestion from its own text until the host chooses; no tradition is the default.
 */
final class HomeSections
{
    /** Words that mark a seasonal or cultural celebration. */
    private const CELEBRATION_WORDS = ['independence', 'heritage', 'holiday', 'lunar new year', 'carnival', 'juneteenth',
        'thanksgiving', 'christmas', 'kwanzaa', 'diwali', 'emancipation', 'black history', 'hispanic heritage', 'new year'];

    /** Words that mark live music, across genres. */
    private const MUSIC_PATTERN = '/\b(live music|concert|band|dj|jazz|gospel|reggae|dancehall|salsa|samba|soca|kompa|afrobeats|hip[- ]hop|r&b|blues|mariachi|bachata|k-pop|bhangra)\b/u';

    /** Upcoming celebrations are featured only when they fall within this many days. */
    private const SEASONAL_WINDOW_DAYS = 120;

    /** Cache-key prefix from config/performance.php. */
    private static function cachePrefix(): string
    {
        return (string) config('performance.cache.prefix', 'perf:');
    }

    /** @return Collection<int, Event> published events that have not yet happened, soonest first */
    public static function upcoming(): Collection
    {
        // The result is cached briefly (config/performance.php): the homepage and the JSON feed run this
        // identical bounded query on every request, and event writes flush it via self::flush().
        return Cache::remember(self::cachePrefix().'upcoming-events',
            (int) config('performance.cache.upcoming_events_ttl', 60),
            function (): Collection {
                // Homepage sections only display four events apiece. Bound the source set so a growing event
                // catalog cannot turn each homepage request into a full-table load.
                return Event::allTenants()->with(['menuItems' => fn ($query) => $query->where('is_active', true),
                    // Cards resolve covers through coverImage()/visiblePhotos(); without this every
                    // flyer-less event lazy-loads its media rows one query at a time.
                    'mediaItems'])
                    ->where('status', 'published')
                    ->where('visibility', 'public')
                    ->orderByDesc('is_featured')
                    // A superset (yesterday's date, or a stored end still ahead); hasEnded makes the final call.
                    ->where(fn ($query) => $query->whereNull('event_date_iso')->orWhereDate('event_date_iso', '>=', now()->subDay()->toDateString())
                        ->orWhere('ends_at', '>', now()))
                    ->orderByRaw('event_date_iso IS NULL')->orderBy('event_date_iso')->orderBy('start_time')->limit(500)->get()
                    ->reject(fn (Event $e) => EventListing::hasEnded($e))->values();
            });
    }

    /**
     * The four most recent past events, newest first, for the homepage's "Recently happened" rail (decision 0013).
     * "Past" is EventLifecycle::hasEnded, through EventListing; the query is a bounded superset checked against it.
     *
     * @return Collection<int, Event>
     */
    public static function recentPast(): Collection
    {
        return Cache::remember(self::cachePrefix().'recent-past-events',
            (int) config('performance.cache.upcoming_events_ttl', 60),
            fn (): Collection => Event::allTenants()->with(['menuItems' => fn ($query) => $query->where('is_active', true), 'mediaItems'])
                ->where('status', 'published')
                ->where('visibility', 'public')
                ->whereNotNull('event_date_iso')
                ->where('event_date_iso', '<=', now()->addDay()->toDateString())
                ->orderByDesc('event_date_iso')->orderByDesc('starts_at')->limit(12)->get()
                ->filter(fn (Event $e) => EventListing::hasEnded($e))->take(4)->values());
    }

    /**
     * Drop every homepage cache entry. Called when an event or target market changes so a publish,
     * edit, cancellation or delete shows up on the next request instead of after the TTL.
     */
    public static function flush(): void
    {
        $prefix = self::cachePrefix();
        Cache::forget($prefix.'upcoming-events');
        Cache::forget($prefix.'recent-past-events');
        Cache::forget($prefix.'markets:enabled');
        Cache::forget($prefix.'markets:featured-keys');
        Cache::forget($prefix.'markets:all');

        // Per-market homepage payloads are keyed dynamically; a small registry tracks the keys in use.
        $keys = Cache::get($prefix.'home-sections:keys', []);
        foreach ((array) $keys as $key) {
            Cache::forget($key);
        }
        Cache::forget($prefix.'home-sections:keys');
    }

    /** Remember a dynamic homepage key and register it so flush() can drop it later. */
    private static function rememberHomepage(string $key, int $ttl, \Closure $callback): mixed
    {
        $prefix = self::cachePrefix();
        $keys = array_values(array_unique(array_merge(
            (array) Cache::get($prefix.'home-sections:keys', []),
            [$key]
        )));
        Cache::put($prefix.'home-sections:keys', array_slice($keys, -100), now()->addDay());

        return Cache::remember($key, $ttl, $callback);
    }

    /** @return list<string> the labels of the traditions an event celebrates */
    public static function traditions(Event $event): array
    {
        return $event->traditionLabels();
    }

    /**
     * @return array{
     *     featured: Collection<int, Event>, near: Collection<int, Event>, foodFestivals: Collection<int, Event>,
     *     foodTraditions: Collection<int, Event>, music: Collection<int, Event>, culture: Collection<int, Event>,
     *     family: Collection<int, Event>, seasonal: Collection<int, Event>, trending: Collection<int, Event>,
     *     organizers: Collection<int, array{name: string, count: int, cities: string}>, markets: Collection<int, TargetMarket>,
     *     traditions: array<string, int>, market: ?TargetMarket
     * }
     */
    public static function build(?TargetMarket $market = null): array
    {
        // The whole payload is cached per market (config/performance.php); event/market writes call
        // self::flush() so stale sections never outlive a publish or an edit by more than the TTL.
        return self::rememberHomepage(
            self::cachePrefix().'home-sections:'.($market->id ?? 'all'),
            (int) config('performance.cache.homepage_ttl', 120),
            fn (): array => self::buildUncached($market)
        );
    }

    /** @return array<string, mixed> the uncached homepage payload (see build()) */
    private static function buildUncached(?TargetMarket $market = null): array
    {
        $events = self::upcoming();
        $featuredMarkets = Cache::remember(self::cachePrefix().'markets:featured-keys',
            (int) config('performance.cache.markets_ttl', 300),
            fn () => TargetMarket::where('is_enabled', true)->where('is_featured', true)->get()
                ->map(fn (TargetMarket $m) => self::marketKey($m->state_code, $m->city))->all());

        $category = fn (Event $e) => strtolower((string) $e->category);
        $isFood = fn (Event $e) => str_contains($category($e), 'food');
        $isFestival = fn (Event $e) => $isFood($e) && (str_contains($category($e), 'festival') || str_contains(strtolower((string) $e->title), 'festival'));

        $featured = $events->filter(fn (Event $e) => in_array(self::marketKey($e->state_code, $e->city), $featuredMarkets, true))->take(4);
        if ($featured->count() < 4) {
            $featured = $featured->concat($events->diff($featured)->take(4 - $featured->count()));
        }

        $foodFestivals = self::diverse($events->filter($isFestival), 4);
        $foodTraditions = self::diverse($events->filter(fn (Event $e) => $isFood($e) && ! $isFestival($e)), 4);

        $near = collect();
        if ($market) {
            $near = $events->filter(fn (Event $e) => $e->state_code === $market->state_code)
                ->sortBy(fn (Event $e) => strcasecmp((string) $e->city, $market->city) === 0 ? 0 : 1)->take(4)->values();
        }

        $seasonalCutoff = now()->addDays(self::SEASONAL_WINDOW_DAYS)->toDateString();

        $counts = $events->groupBy(fn (Event $e) => self::marketKey($e->state_code, $e->city))->map->count();
        $markets = Cache::remember(self::cachePrefix().'markets:enabled',
            (int) config('performance.cache.markets_ttl', 300),
            fn () => TargetMarket::where('is_enabled', true)->orderByDesc('is_featured')->orderBy('discovery_priority')->orderBy('city')->get())
            ->map(function (TargetMarket $m) use ($counts) {
                $m->setAttribute('upcoming_count', (int) ($counts[self::marketKey($m->state_code, $m->city)] ?? 0));

                return $m;
            })
            ->filter(fn (TargetMarket $m) => $m->getAttribute('upcoming_count') > 0)->take(12)->values();

        $traditionCounts = [];
        foreach (array_column((array) config('traditions', []), 'label') as $label) {
            $count = $events->filter(fn (Event $e) => in_array($label, self::traditions($e), true))->count();
            if ($count > 0) {
                $traditionCounts[$label] = $count;
            }
        }

        // Trending: real demand — confirmed orders per event, one per tradition first so the rail
        // shows a range of cuisines rather than several events of the same kind.
        $orderCounts = Order::withoutGlobalScopes()
            ->whereIn('event_id', $events->pluck('id'))
            ->whereIn('status', ['paid', 'confirmed', 'partially_refunded'])
            ->selectRaw('event_id, COUNT(*) as orders_count')->groupBy('event_id')->pluck('orders_count', 'event_id');
        $trending = self::diverse(
            $events->sortByDesc(fn (Event $e) => (int) ($orderCounts[$e->id] ?? 0))->values(),
            8
        );

        // Featured organizers: the hosts with the most upcoming public events.
        $organizers = $events
            ->filter(fn (Event $e) => $e->organizer_id || $e->organizer_name)
            ->groupBy(fn (Event $e) => $e->organizer_id ?: 'name:'.mb_strtolower((string) $e->organizer_name))
            ->map(function (Collection $group) {
                $first = $group->first();

                return [
                    'name' => $first->organizer_name ?: 'EventBite Host',
                    'count' => $group->count(),
                    'cities' => $group->pluck('city')->filter()->unique()->take(2)->implode(', '),
                ];
            })
            ->sortByDesc('count')->take(6)->values();

        return [
            'trending' => $trending,
            'organizers' => $organizers,
            'featured' => $featured->values(),
            'near' => $near,
            'foodFestivals' => $foodFestivals,
            'foodTraditions' => $foodTraditions,
            // Live music of every kind; no single genre gets a section of its own.
            'music' => self::diverse($events->filter(fn (Event $e) => str_contains($category($e), 'music') || preg_match(self::MUSIC_PATTERN, self::text($e)) === 1), 4),
            'culture' => $events->filter(fn (Event $e) => preg_match('/cultur|communit|heritage|celebrat/', $category($e).' '.strtolower((string) $e->title)) === 1)->take(4)->values(),
            'family' => $events->filter(fn (Event $e) => str_contains($category($e), 'family') || self::hasFamilyTickets($e))->take(4)->values(),
            'seasonal' => $events->filter(fn (Event $e) => ($e->event_date_iso ?? '9999') <= $seasonalCutoff
                && collect(self::CELEBRATION_WORDS)->contains(fn ($w) => str_contains(strtolower($e->title.' '.$e->tagline), $w)))->take(4)->values(),
            'markets' => $markets,
            'traditions' => $traditionCounts,
            'market' => $market,
            'recentPast' => self::recentPast(),
        ];
    }

    public static function marketKey(?string $state, ?string $city): string
    {
        return strtoupper((string) $state).':'.strtolower(trim((string) $city));
    }

    /** Lower-case text the event says about itself: title, tagline, description, category and active menu. */
    public static function text(Event $event): string
    {
        $menu = $event->menuItems->where('is_active', true)->map(fn ($item) => $item->name.' '.$item->description)->implode(' ');

        return strtolower(implode(' ', [$event->title, $event->tagline, $event->description, $event->category, $menu]));
    }

    private static function hasFamilyTickets(Event $event): bool
    {
        return collect(is_array($event->ticket_tiers) ? $event->ticket_tiers : [])
            ->contains(fn ($tier) => is_array($tier) && preg_match('/family|child|kids/i', (string) ($tier['name'] ?? '')) === 1);
    }

    /**
     * Up to $limit events, soonest first, but taking one per tradition before repeating a tradition, so a
     * section shows a range of cuisines rather than several events of the same kind.
     *
     * @param  Collection<int, Event>  $events
     * @return Collection<int, Event>
     */
    private static function diverse(Collection $events, int $limit): Collection
    {
        $picked = collect();
        $seen = [];
        foreach ($events as $event) {
            $traditions = self::traditions($event);
            if ($traditions === [] || array_diff($traditions, $seen) !== []) {
                $picked->push($event);
                $seen = array_merge($seen, $traditions);
            }
            if ($picked->count() >= $limit) {
                return $picked->values();
            }
        }

        return $picked->concat($events->diff($picked))->take($limit)->values();
    }
}
