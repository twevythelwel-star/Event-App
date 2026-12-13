<?php

declare(strict_types=1);

namespace App\Services\Discovery;

use App\Enums\EventLifecycle;
use App\Models\Event;
use App\Services\Checkout\ListingStock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The "Past events" tab of event discovery (decision 0013): published, public events that are over, most recent
 * first, narrowed by the same search, category, place and date filters as upcoming events (EventSearchService).
 *
 * "Over" is EventLifecycle::hasEnded. The query is a superset (completed, ended, or dated no later than tomorrow
 * to absorb time zones); each page is then checked against the rule itself. Price and availability filters are
 * left out: nothing past is on sale.
 */
final class PastEventSearch
{
    private const PER_PAGE = 24;

    public function __construct(private readonly EventSearchService $search) {}

    /** @return array{paginator: LengthAwarePaginator<int, Event>, facets: array<string, mixed>, filters: array<string, mixed>, sort: string, stock: array<string, array{sold: array<string, int>, held: array<string, int>}>, map_pins: list<array<string, mixed>>} */
    public function search(Request $request): array
    {
        $filters = $this->search->filtersFrom($request);
        $query = $this->baseQuery();
        $this->search->applyFilters($query, $filters);
        $facets = $this->search->facets(clone $query);
        // A category listing (?category=) narrows after the facets, as on the upcoming side.
        if ($filters['category'] !== '') {
            $query->whereRaw('LOWER(category) = ?', [mb_strtolower((string) $filters['category'])]);
        }

        $paginator = $query->orderByDesc('event_date_iso')->orderByDesc('starts_at')->orderByDesc('created_at')
            ->paginate(self::PER_PAGE)->withQueryString();
        $paginator->setCollection($paginator->getCollection()->filter(fn (Event $event) => EventLifecycle::hasEnded($event))->values());

        return [
            'paginator' => $paginator,
            'facets' => $facets,
            'filters' => $filters,
            'sort' => 'date',
            'stock' => ListingStock::forEvents($paginator->getCollection(), $request->user()?->id),
            'map_pins' => [],
        ];
    }

    /**
     * Published, public events that may be over: completed, ended, or (with no end stored) dated no later than
     * tomorrow in UTC, which covers every time zone.
     *
     * @return Builder<Event>
     */
    private function baseQuery(): Builder
    {
        return Event::allTenants()->with(['menuItems' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order'), 'mediaItems'])
            ->where('status', 'published')
            ->where('visibility', 'public')
            ->where(fn ($q) => $q->whereNotNull('completed_at')
                ->orWhere('ends_at', '<=', now())
                ->orWhere(fn ($undated) => $undated->whereNull('ends_at')->whereNotNull('event_date_iso')
                    ->where('event_date_iso', '<=', now()->addDay()->toDateString())));
    }
}
