<?php

declare(strict_types=1);

namespace App\Services\Discovery;

use App\Models\Event;
use App\Models\SearchLog;
use App\Services\Checkout\ListingStock;
use App\Services\Checkout\TicketTierCatalog;
use App\Services\Events\MapLocationService;
use App\Services\PhotoLibrary;
use App\Support\EventListing;
use Carbon\CarbonInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Server-side faceted discovery search. Every filter runs in SQL against the full catalog —
 * not just the current page — and the chosen filters live in the URL (withQueryString), so a
 * filtered view is shareable and indexable. Every executed search is logged to search_logs
 * for search analytics.
 */
final class EventSearchService
{
    /** Query-string keys this service owns (everything else on the URL is ignored). */
    public const FILTER_KEYS = [
        'q', 'kind', 'category', 'city', 'state', 'zip', 'from', 'to', 'date', 'bucket', 'tradition', 'when',
        'price_min', 'price_max', 'available', 'free', 'near', 'sort', 'per_page',
    ];

    /** @return array{paginator: LengthAwarePaginator<int, Event>, facets: array, filters: array, sort: string, stock: array<string, array{sold: array<string, int>, held: array<string, int>}>, map_pins: list<array<string, mixed>>} */
    public function search(Request $request): array
    {
        $filters = $this->filtersFrom($request);
        $includePast = in_array($filters['when'], ['all', '2027'], true);
        $base = $this->baseQuery($includePast);

        $this->applyFilters($base, $filters);

        // Facets are computed on the text+location-filtered set (before price/date facets
        // narrow it), so each facet shows what choosing it would still leave.
        $facets = $this->facets($base);

        // Price range, "free" and price/relevance sorts now run natively in SQL against the
        // indexed min_ticket_price_minor / max_ticket_price_minor / has_free_tier columns.
        // Only the heuristic tradition/cuisine matcher (which also inspects menu item text) needs PHP.
        $needsPhp = $filters['tradition'] !== '';

        if ($needsPhp) {
            [$paginator, $mapPins] = $this->phpFilteredPaginate(clone $base, $filters, $request);
        } else {
            $query = (clone $base);
            $this->applyFacets($query, $filters);
            $this->applySort($query, $filters);

            $mapPins = $this->collectMapPins(clone $query, $includePast);

            $perPage = min(48, max(12, (int) $request->query('per_page', 24)));
            $paginator = $query->paginate($perPage)->withQueryString();
            if (! $includePast) {
                // Keep only events that haven't ended (same rule the listing always used).
                $paginator->setCollection($paginator->getCollection()
                    ->reject(fn (Event $event) => EventListing::hasEnded($event))->values());
            }
        }

        $this->log($request, $filters, $paginator->total());

        // Sold/held counts for the whole page in two grouped queries; cards would otherwise
        // run availability lookups per event (and again for the price).
        $stock = ListingStock::forEvents($paginator->getCollection(), $request->user()?->id);

        return [
            'paginator' => $paginator,
            'facets' => $facets,
            'filters' => $filters,
            'sort' => $filters['sort'],
            'stock' => $stock,
            'map_pins' => $mapPins,
        ];
    }

    /**
     * The published, public, not-yet-ended catalog every search starts from. The date bound is a superset (from
     * yesterday's date, or any event whose stored end is still ahead) so an event running past midnight or over
     * several days stays listed; EventLifecycle::hasEnded, through EventListing, makes the final call (decision 0013).
     *
     * @return Builder<Event>
     */
    private function baseQuery(bool $includePast = false): Builder
    {
        $query = Event::allTenants()->with(['menuItems' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order'),
            // Cards resolve covers through visiblePhotos(); without this every flyer-less event lazy-loads its media.
            'mediaItems'])
            ->where('status', 'published')
            ->where('visibility', 'public');

        if (! $includePast) {
            $query->where(fn ($q) => $q->whereNull('event_date_iso')->orWhereDate('event_date_iso', '>=', now()->subDay()->toDateString())
                ->orWhere('ends_at', '>', now()));
        }

        return $query;
    }

    /** @return array<string, mixed> normalized filter values */
    public function filtersFrom(Request $request): array
    {
        $str = fn (string $key) => trim((string) $request->query($key, ''));

        // Homepage/legacy links send city as "STATE:city-name"; split it into the two facets.
        $cityParam = $str('city');
        $cityState = '';
        if (str_contains($cityParam, ':')) {
            [$cityState, $cityParam] = explode(':', $cityParam, 2) + ['', ''];
            $cityParam = trim($cityParam);
        }

        // The legacy "This Weekend" preset resolves to an explicit from/to range.
        [$from, $to] = [$this->date($str('from')), $this->date($str('to'))];
        if ($str('date') === 'weekend' && $from === null) {
            $saturday = now()->startOfWeek(CarbonInterface::SATURDAY);
            if ($saturday->isPast()) {
                $saturday->addWeek();
            }
            $from = $saturday->toDateString();
            $to = $saturday->copy()->addDay()->toDateString();
        }

        // Legacy/homepage links send category=<bucket>; treat the four discovery buckets as
        // the broader category-text filter rather than an exact category match.
        $categoryParam = mb_substr($str('category'), 0, 80);
        $bucketParam = $str('bucket');
        if (in_array(mb_strtolower($categoryParam), ['music', 'food', 'sports', 'culture'], true)) {
            $bucketParam = mb_strtolower($categoryParam);
            $categoryParam = '';
        }

        return [
            'q' => mb_substr($str('q'), 0, 120),
            'kind' => mb_substr($str('kind'), 0, 60),
            'bucket' => in_array($bucketParam, ['music', 'food', 'sports', 'culture'], true) ? $bucketParam : '',
            'category' => $categoryParam,
            // Cuisine/tradition filter: only keys that exist in config/traditions.php are accepted.
            'tradition' => self::traditionKey($str('tradition')),
            'city' => mb_substr($cityParam, 0, 80),
            'state' => strtoupper(mb_substr($cityState !== '' ? $cityState : $str('state'), 0, 2)),
            'zip' => mb_substr($str('zip'), 0, 10),
            'from' => $from,
            'to' => $to,
            'price_min' => is_numeric($request->query('price_min')) ? max(0, (float) $request->query('price_min')) : null,
            'price_max' => is_numeric($request->query('price_max')) ? max(0, (float) $request->query('price_max')) : null,
            'available' => $request->boolean('available'),
            'free' => $request->boolean('free'),
            'near' => $this->near($str('near')),
            'sort' => in_array($str('sort'), ['date', 'relevance', 'price_asc', 'price_desc', 'distance'], true) ? $str('sort') : 'date',
            'when' => in_array($str('when'), ['past', 'all', '2027'], true) ? $str('when') : 'upcoming',
        ];
    }

    /** A tradition key from config/traditions.php, or '' when the value is not one. */
    private static function traditionKey(string $value): string
    {
        return array_key_exists($value, (array) config('traditions', [])) ? $value : '';
    }

    private function date(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }

    /** "lat,lng" within sane bounds, or null. */
    private function near(string $value): ?array
    {
        if (! preg_match('/^(-?\d{1,2}(?:\.\d+)?),\s*(-?\d{1,3}(?:\.\d+)?)$/', $value, $m)) {
            return null;
        }
        [$lat, $lng] = [(float) $m[1], (float) $m[2]];
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            return null;
        }

        return ['lat' => $lat, 'lng' => $lng];
    }

    /**
     * Text, kind, location and date filters — the set facets are computed over.
     *
     * @param  Builder<Event>  $query
     */
    public function applyFilters(Builder $query, array $filters): void
    {
        if ($filters['q'] !== '') {
            $rawQuery = trim((string) $filters['q']);
            $term = '%'.mb_strtolower($rawQuery).'%';
            $connection = $query->getConnection();
            $driver = $connection instanceof Connection ? $connection->getDriverName() : 'sqlite';

            $query->where(function ($q) use ($rawQuery, $term, $driver): void {
                if ($driver === 'mysql' && mb_strlen($rawQuery) >= 3) {
                    $q->whereRaw('MATCH(title, tagline, description) AGAINST (? IN NATURAL LANGUAGE MODE)', [$rawQuery]);
                } elseif ($driver === 'pgsql' && mb_strlen($rawQuery) >= 2) {
                    $q->whereRaw(
                        "to_tsvector('english', COALESCE(title, '') || ' ' || COALESCE(tagline, '') || ' ' || COALESCE(description, '')) @@ plainto_tsquery('english', ?)",
                        [$rawQuery]
                    );
                }

                $q->orWhereRaw('LOWER(title) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(tagline, \'\')) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(description, \'\')) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(category, \'\')) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(city, \'\')) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(venue_name, \'\')) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(organizer_name, \'\')) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(source_organizer_name, \'\')) LIKE ?', [$term]);
            });
        }

        // "Explore by Category" shortcuts: broad buckets matched against the category text,
        // the same grouping the old client-side filter used.
        if ($filters['bucket'] !== '') {
            $patterns = [
                'music' => ['%music%', '%concert%', '%dj%', '%band%', '%nightlife%'],
                'food' => ['%food%', '%cookout%', '%culinary%', '%restaurant%', '%feast%', '%fish fry%'],
                'sports' => ['%sport%', '%fitness%', '%game%', '%tournament%', '%marathon%'],
                'culture' => ['%cultur%', '%heritage%', '%parade%', '%festival%'],
            ][$filters['bucket']] ?? [];
            $query->where(function ($q) use ($patterns) {
                foreach ($patterns as $pattern) {
                    $q->orWhere('category', 'like', $pattern);
                }
            });
        }

        if ($filters['kind'] !== '') {
            $kind = $filters['kind'];
            $subjects = PhotoLibrary::subjects();
            $keys = array_key_exists($kind, $subjects) ? [$kind] : array_keys(array_filter($subjects, fn ($s) => $s['group'] === $kind));
            $query->whereIn('photo_subject', $keys ?: ['__none__']);
        }

        if ($filters['state'] !== '') {
            $query->where('state_code', $filters['state']);
        }
        if ($filters['city'] !== '') {
            $query->whereRaw('LOWER(city) = ?', [mb_strtolower($filters['city'])]);
        }
        if ($filters['zip'] !== '') {
            $query->where('zip_code', 'like', $filters['zip'].'%');
        }
        if ($filters['from'] !== null) {
            $query->whereDate('event_date_iso', '>=', $filters['from']);
        }
        if ($filters['to'] !== null) {
            $query->whereDate('event_date_iso', '<=', $filters['to']);
        }
        if ($filters['near'] !== null) {
            // Haversine distance in miles; events without coordinates can't match "near me".
            [$lat, $lng] = [$filters['near']['lat'], $filters['near']['lng']];
            $query->whereNotNull('latitude')->whereNotNull('longitude')
                ->whereRaw(
                    '(3959 * ACOS(LEAST(1.0, COS(RADIANS(?)) * COS(RADIANS(latitude)) * COS(RADIANS(longitude) - RADIANS(?)) + SIN(RADIANS(?)) * SIN(RADIANS(latitude))))) <= 50',
                    [$lat, $lng, $lat]
                );
        }
    }

    /**
     * Facet filters expressible in SQL (category, ordering availability, free tier, and indexed minor-unit price bounds).
     *
     * @param  Builder<Event>  $query
     */
    private function applyFacets(Builder $query, array $filters, bool $includePriceFilters = true): void
    {
        if ($filters['category'] !== '') {
            $query->whereRaw('LOWER(category) = ?', [mb_strtolower($filters['category'])]);
        }
        if ($filters['available']) {
            $query->where('is_ordering_open', true);
        }
        if (! $includePriceFilters) {
            return;
        }
        if ($filters['free']) {
            $query->whereNotNull('min_ticket_price_minor')->where('min_ticket_price_minor', 0);
        }
        if ($filters['price_min'] !== null || $filters['price_max'] !== null) {
            $minMinor = $filters['price_min'] !== null ? (int) round($filters['price_min'] * 100) : null;
            $maxMinor = $filters['price_max'] !== null ? (int) round($filters['price_max'] * 100) : null;
            $nullAllowed = ($minMinor === null || $minMinor <= 0) && ($maxMinor === null || $maxMinor >= 0);

            $query->where(function (Builder $q) use ($minMinor, $maxMinor, $nullAllowed): void {
                $q->where(function (Builder $priced) use ($minMinor, $maxMinor): void {
                    $priced->whereNotNull('min_ticket_price_minor');
                    if ($minMinor !== null) {
                        $priced->where('min_ticket_price_minor', '>=', $minMinor);
                    }
                    if ($maxMinor !== null) {
                        $priced->where('min_ticket_price_minor', '<=', $maxMinor);
                    }
                });

                if ($nullAllowed) {
                    $q->orWhereNull('min_ticket_price_minor');
                }
            });
        }
    }

    /**
     * Price range / "free" / price-sort filtering in PHP. Loads only the columns needed to
     * compute each event's cheapest tier price, filters and orders, then hydrates just the
     * requested page of full models (with menu items) in the computed order.
     *
     * @param  Builder<Event>  $base
     * @return array{0: LengthAwarePaginator<int, Event>, 1: list<array<string, mixed>>}
     */
    private function phpFilteredPaginate(Builder $base, array $filters, Request $request): array
    {
        $this->applyFacets($base, $filters, includePriceFilters: false);
        $rows = (clone $base)
            ->with(['menuItems' => fn ($q) => $q->where('is_active', true)->select('id', 'event_id', 'name', 'description', 'is_active')])
            ->select(['id', 'ticket_tiers', 'currency', 'is_ordering_open', 'event_date_iso', 'start_time', 'completed_at', 'created_at',
                'title', 'tagline', 'description', 'category', 'traditions', 'city', 'state_code', 'venue_name', 'date_str',
                'latitude', 'longitude', 'is_featured'])
            ->get();

        $priced = $rows->map(function (Event $event) {
            $event->setAttribute('_from_price_minor', $this->fromPriceMinor($event));

            return $event;
        });

        if ($filters['available']) {
            $priced = $priced->where('is_ordering_open', true);
        }
        if ($filters['free']) {
            // "Free" = at least one priced tier and nothing above zero.
            $priced = $priced->filter(fn (Event $e) => $e->getAttribute('_from_price_minor') !== null
                && $e->getAttribute('_from_price_minor') === 0)->values();
        }
        if ($filters['tradition'] !== '') {
            // traditionKeys() reads the host's chosen traditions, or suggests them from the event's
            // own text and active menu — the same rule the event page and homepage use.
            $priced = $priced->filter(fn (Event $e) => in_array($filters['tradition'], $e->traditionKeys(), true))->values();
        }
        if ($filters['price_min'] !== null || $filters['price_max'] !== null) {
            $minMinor = $filters['price_min'] !== null ? (int) round($filters['price_min'] * 100) : null;
            $maxMinor = $filters['price_max'] !== null ? (int) round($filters['price_max'] * 100) : null;
            $priced = $priced->filter(function (Event $e) use ($minMinor, $maxMinor) {
                $price = $e->getAttribute('_from_price_minor');
                if ($price === null) {
                    // No priced tiers: only a range that includes zero can match.
                    return ($minMinor === null || $minMinor <= 0) && ($maxMinor === null || $maxMinor >= 0);
                }

                return ($minMinor === null || $price >= $minMinor) && ($maxMinor === null || $price <= $maxMinor);
            })->values();
        }

        $sort = $filters['sort'];
        $needle = mb_strtolower(trim((string) $filters['q']));
        $sorted = match ($sort) {
            'relevance' => $needle !== ''
                ? $priced->sortByDesc(fn (Event $e) => $this->phpRelevanceScore($e, $needle))->values()
                : $priced->sortBy(fn (Event $e) => sprintf('%s|%s|%s',
                    $e->event_date_iso ? '0'.$e->event_date_iso : '1',
                    $e->start_time ?: '99:99',
                    $e->created_at->timestamp ?? 0
                ))->values(),
            'price_asc' => $priced->sortBy(fn (Event $e) => $e->getAttribute('_from_price_minor') ?? PHP_INT_MAX)->values(),
            'price_desc' => $priced->sortByDesc(fn (Event $e) => $e->getAttribute('_from_price_minor') ?? -1)->values(),
            default => $priced->sortBy(fn (Event $e) => sprintf('%s|%s|%s',
                $e->event_date_iso ? '0'.$e->event_date_iso : '1',
                $e->start_time ?: '99:99',
                $e->created_at->timestamp ?? 0
            ))->values(),
        };

        $perPage = min(48, max(12, (int) $request->query('per_page', 24)));
        $page = max(1, (int) $request->query('page', 1));
        $slice = $sorted->forPage($page, $perPage)->values();

        // Hydrate the page's models with the same eager loads the normal path uses.
        $models = Event::allTenants()
            ->with(['menuItems' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order')])
            ->whereIn('id', $slice->pluck('id'))
            ->get()
            ->keyBy('id');
        $ordered = $slice->map(fn (Event $stub) => $models->get($stub->id))->filter();
        if (! in_array($filters['when'], ['all', '2027'], true)) {
            $ordered = $ordered->reject(fn (Event $event) => EventListing::hasEnded($event));
        }
        $ordered = $ordered->values();

        $mapPins = $sorted
            ->filter(fn (Event $e) => $e->latitude !== null && $e->longitude !== null
                && (in_array($filters['when'], ['all', '2027'], true) || ! EventListing::hasEnded($e)))
            ->take(500)
            ->map(fn (Event $e) => $this->formatMapPin($e))
            ->values()
            ->all();

        $paginator = new LengthAwarePaginator($ordered, $sorted->count(), $perPage, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);

        return [$paginator, $mapPins];
    }

    /**
     * Lightweight coordinates for every filtered event with a verified pin (beyond the current page slice).
     *
     * @param  Builder<Event>  $query
     * @return list<array<string, mixed>>
     */
    private function collectMapPins(Builder $query, bool $includePast = false): array
    {
        return $query->withoutEagerLoads()
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->select(['id', 'title', 'city', 'state_code', 'venue_name', 'date_str', 'event_date_iso', 'start_time', 'ends_at', 'completed_at', 'timezone', 'latitude', 'longitude', 'is_featured'])
            ->limit(500)
            ->get()
            ->when(! $includePast, fn ($events) => $events->reject(fn (Event $e) => EventListing::hasEnded($e)))
            ->map(fn (Event $e) => $this->formatMapPin($e))
            ->values()
            ->all();
    }

    /**
     * @return array{id: string, title: string, venue: string, date: string, lat: float, lng: float, url: string, featured: bool}
     */
    private function formatMapPin(Event $event): array
    {
        $location = trim(implode(', ', array_filter([$event->venue_name, $event->city, $event->state_code])));

        return [
            'id' => (string) $event->id,
            'title' => (string) $event->title,
            'venue' => $location,
            'date' => (string) ($event->date_str ?? ''),
            'lat' => (float) $event->latitude,
            'lng' => (float) $event->longitude,
            'url' => route('events.show', $event->id),
            'directions' => MapLocationService::directionsUrl((float) $event->latitude, (float) $event->longitude),
            'featured' => (bool) $event->is_featured,
        ];
    }

    /** Cheapest sellable tier price in minor units, or null when the event has no priced tiers. */
    private function fromPriceMinor(Event $event): ?int
    {
        $currency = strtoupper((string) ($event->currency ?: 'USD'));
        $prices = [];
        foreach ((array) ($event->ticket_tiers ?? []) as $tier) {
            if (! is_array($tier)) {
                continue;
            }
            $minor = TicketTierCatalog::priceMinorFor($tier, $currency);
            if ($minor !== null) {
                $prices[] = $minor;
            }
        }

        return $prices === [] ? null : min($prices);
    }

    /**
     * @param  Builder<Event>  $query
     */
    private function applySort(Builder $query, array $filters): void
    {
        match ($filters['sort']) {
            'price_asc' => $query->orderByRaw('min_ticket_price_minor IS NULL ASC')
                ->orderBy('min_ticket_price_minor', 'asc')
                ->orderByRaw('event_date_iso IS NULL')
                ->orderBy('event_date_iso'),
            'price_desc' => $query->orderByRaw('min_ticket_price_minor IS NULL ASC')
                ->orderBy('min_ticket_price_minor', 'desc')
                ->orderByRaw('event_date_iso IS NULL')
                ->orderBy('event_date_iso'),
            'relevance' => $this->applyRelevanceSort($query, (string) $filters['q']),
            'distance' => $filters['near'] !== null
                ? $query->orderByRaw(
                    '(3959 * ACOS(LEAST(1.0, COS(RADIANS(?)) * COS(RADIANS(latitude)) * COS(RADIANS(longitude) - RADIANS(?)) + SIN(RADIANS(?)) * SIN(RADIANS(latitude))))) ASC',
                    [$filters['near']['lat'], $filters['near']['lng'], $filters['near']['lat']]
                )
                : $query->orderByRaw('event_date_iso IS NULL')->orderBy('event_date_iso'),
            default => $query->orderByRaw('event_date_iso IS NULL')->orderBy('event_date_iso')->orderBy('start_time'),
        };
        $query->orderBy('created_at', 'desc');
    }

    /**
     * Weighted SQL relevance ordering across SQLite, MySQL and PostgreSQL.
     *
     * @param  Builder<Event>  $query
     */
    private function applyRelevanceSort(Builder $query, string $rawQuery): void
    {
        $needle = mb_strtolower(trim($rawQuery));
        if ($needle === '') {
            $query->orderByRaw('event_date_iso IS NULL')->orderBy('event_date_iso')->orderBy('start_time');

            return;
        }

        $exact = $needle;
        $prefix = $needle.'%';
        $substr = '%'.$needle.'%';
        $connection = $query->getConnection();
        $driver = $connection instanceof Connection ? $connection->getDriverName() : 'sqlite';

        if ($driver === 'mysql' && mb_strlen($rawQuery) >= 3) {
            $query->orderByRaw(
                '(CASE WHEN LOWER(title) = ? THEN 120 WHEN LOWER(title) LIKE ? THEN 90 WHEN LOWER(title) LIKE ? THEN 60 ELSE 0 END'
                .' + CASE WHEN LOWER(COALESCE(tagline, \'\')) LIKE ? OR LOWER(COALESCE(category, \'\')) LIKE ? THEN 30 ELSE 0 END'
                .' + CASE WHEN LOWER(COALESCE(city, \'\')) LIKE ? OR LOWER(COALESCE(venue_name, \'\')) LIKE ? THEN 25 ELSE 0 END'
                .' + (MATCH(title, tagline, description) AGAINST (? IN NATURAL LANGUAGE MODE) * 20)) DESC',
                [$exact, $prefix, $substr, $substr, $substr, $substr, $substr, $rawQuery]
            );
        } elseif ($driver === 'pgsql' && mb_strlen($rawQuery) >= 2) {
            $query->orderByRaw(
                '(CASE WHEN LOWER(title) = ? THEN 120 WHEN LOWER(title) LIKE ? THEN 90 WHEN LOWER(title) LIKE ? THEN 60 ELSE 0 END'
                .' + CASE WHEN LOWER(COALESCE(tagline, \'\')) LIKE ? OR LOWER(COALESCE(category, \'\')) LIKE ? THEN 30 ELSE 0 END'
                .' + (ts_rank(to_tsvector(\'english\', COALESCE(title, \'\') || \' \' || COALESCE(tagline, \'\') || \' \' || COALESCE(description, \'\')), plainto_tsquery(\'english\', ?)) * 40)) DESC',
                [$exact, $prefix, $substr, $substr, $substr, $rawQuery]
            );
        } else {
            $query->orderByRaw(
                '(CASE WHEN LOWER(title) = ? THEN 120 WHEN LOWER(title) LIKE ? THEN 90 WHEN LOWER(title) LIKE ? THEN 60 ELSE 0 END'
                .' + CASE WHEN LOWER(COALESCE(tagline, \'\')) LIKE ? OR LOWER(COALESCE(category, \'\')) LIKE ? THEN 30 ELSE 0 END'
                .' + CASE WHEN LOWER(COALESCE(city, \'\')) LIKE ? OR LOWER(COALESCE(venue_name, \'\')) LIKE ? OR LOWER(COALESCE(organizer_name, \'\')) LIKE ? THEN 25 ELSE 0 END'
                .' + CASE WHEN LOWER(COALESCE(description, \'\')) LIKE ? THEN 10 ELSE 0 END'
                .' + CASE WHEN is_featured = 1 THEN 5 ELSE 0 END) DESC',
                [$exact, $prefix, $substr, $substr, $substr, $substr, $substr, $substr, $substr]
            );
        }

        $query->orderByRaw('event_date_iso IS NULL')->orderBy('event_date_iso')->orderBy('start_time');
    }

    private function phpRelevanceScore(Event $event, string $needle): int
    {
        $title = mb_strtolower((string) $event->title);
        $score = 0;
        if ($title === $needle) {
            $score += 120;
        } elseif (str_starts_with($title, $needle)) {
            $score += 90;
        } elseif (str_contains($title, $needle)) {
            $score += 60;
        }
        if (str_contains(mb_strtolower((string) $event->tagline), $needle) || str_contains(mb_strtolower((string) $event->category), $needle)) {
            $score += 30;
        }
        if (str_contains(mb_strtolower((string) $event->city), $needle) || str_contains(mb_strtolower((string) $event->venue_name), $needle)) {
            $score += 25;
        }
        if (str_contains(mb_strtolower((string) $event->description), $needle)) {
            $score += 10;
        }

        return $score + ($event->is_featured ? 5 : 0);
    }

    /**
     * Facet counts for the sidebar: categories, cities and states available under the
     * current text/location/date filters. Aggregate rows, not events, so they are read as plain rows.
     *
     * @param  Builder<Event>  $base
     */
    public function facets(Builder $base): array
    {
        $categories = (clone $base)->whereNotNull('category')->where('category', '!=', '')
            ->selectRaw('LOWER(category) as key, MIN(category) as label, COUNT(*) as count')
            ->groupBy('key')->orderByDesc('count')->limit(12)->toBase()->get();

        $states = (clone $base)->whereNotNull('state_code')->where('state_code', '!=', '')
            ->selectRaw('state_code as key, COUNT(*) as count')
            ->groupBy('state_code')->orderByDesc('count')->limit(20)->toBase()->get();

        $cities = (clone $base)->whereNotNull('city')->where('city', '!=', '')
            ->selectRaw('LOWER(city) as key, MIN(city) as label, state_code, COUNT(*) as count')
            ->groupBy('key', 'state_code')->orderByDesc('count')->limit(20)->toBase()->get();

        return [
            'categories' => $categories,
            'states' => $states,
            'cities' => $cities,
        ];
    }

    /** Type-ahead suggestions: matching event titles, categories and cities. */
    public function suggestions(string $term, int $limit = 8): array
    {
        $term = trim($term);
        if (mb_strlen($term) < 2) {
            return ['events' => [], 'categories' => [], 'cities' => []];
        }
        $like = '%'.mb_strtolower($term).'%';

        $events = $this->baseQuery()
            ->whereRaw('LOWER(title) LIKE ?', [$like])
            ->orderByRaw('event_date_iso IS NULL')->orderBy('event_date_iso')
            ->limit($limit)->get(['id', 'title', 'city', 'state_code', 'event_date_iso']);

        $categories = $this->baseQuery()->whereNotNull('category')->where('category', '!=', '')
            ->whereRaw('LOWER(category) LIKE ?', [$like])
            ->selectRaw('MIN(category) as label, COUNT(*) as count')->groupByRaw('LOWER(category)')->limit(5)->toBase()->get();

        $cities = $this->baseQuery()->whereNotNull('city')->where('city', '!=', '')
            ->whereRaw('LOWER(city) LIKE ?', [$like])
            ->selectRaw('MIN(city) as label, state_code, COUNT(*) as count')->groupByRaw('LOWER(city), state_code')->limit(5)->toBase()->get();

        return ['events' => $events, 'categories' => $categories, 'cities' => $cities];
    }

    /** Persist the search for analytics (best-effort; never breaks the page). */
    private function log(Request $request, array $filters, int $results): void
    {
        try {
            SearchLog::create([
                'query' => $filters['q'] !== '' ? $filters['q'] : null,
                'filters' => array_filter($filters, fn ($v) => $v !== null && $v !== '' && $v !== false && $v !== 'date'),
                'results_count' => $results,
                'user_id' => $request->user()?->id,
                'session_hash' => $request->hasSession() ? substr(hash('sha256', (string) $request->session()->getId()), 0, 32) : null,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Popular searches + zero-result queries for the analytics endpoint. */
    public function analytics(int $days = 30, ?array $organizerIds = null): array
    {
        $since = now()->subDays($days);
        $topTerms = SearchLog::where('created_at', '>=', $since)->whereNotNull('query')
            ->selectRaw('LOWER(query) as term, COUNT(*) as searches, AVG(results_count) as avg_results')
            ->groupBy('term')->orderByDesc('searches')->limit(20)->get();

        $zeroResults = SearchLog::where('created_at', '>=', $since)->where('results_count', 0)
            ->selectRaw('LOWER(COALESCE(query, \'\')) as term, COUNT(*) as searches')
            ->groupBy('term')->orderByDesc('searches')->limit(20)->get();

        $totals = SearchLog::where('created_at', '>=', $since)
            ->selectRaw('COUNT(*) as searches, AVG(results_count) as avg_results')->first();

        return [
            'days' => $days,
            'total_searches' => (int) ($totals->searches ?? 0),
            'avg_results' => round((float) ($totals->avg_results ?? 0), 2),
            'top_terms' => $topTerms,
            'zero_result_terms' => $zeroResults,
        ];
    }
}
