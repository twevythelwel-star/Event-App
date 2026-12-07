<?php

declare(strict_types=1);

namespace App\Services\Host;

use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\HostOperationalRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The records the host dashboard lists in full, loaded once for a scope: events, staff and the operational rule.
 * Orders and cash are read through HostDashboardOrders, as totals and short lists.
 *
 * The scope already decided which organizers are visible, so the tenant global scope is bypassed and the
 * organizer filter is applied explicitly (a multi-organizer host has no single tenant context).
 */
final readonly class HostDashboardRecords
{
    /**
     * @param  Collection<int, Event>  $events  newest first
     * @param  Collection<int, EventWorkerAssignment>  $workers
     */
    public function __construct(
        public Collection $events,
        public Collection $workers,
        public ?HostOperationalRule $operationalRule,
        public HostDashboardOrders $orders,
    ) {}

    public static function load(HostDashboardScope $scope): self
    {
        $events = Event::withoutGlobalScopes()->whereNull('deleted_at');
        $workers = EventWorkerAssignment::withoutGlobalScopes();

        foreach ([$events, $workers] as $query) {
            self::restrictToOrganizers($query, $scope->organizerIds);
        }

        return new self(
            $events->orderByDesc('created_at')->get(),
            $workers->with('user')->get(),
            $scope->tenantId ? HostOperationalRule::where('organizer_id', $scope->tenantId)->first() : null,
            new HostDashboardOrders($scope->organizerIds),
        );
    }

    /**
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @param  list<string>|null  $organizerIds
     */
    private static function restrictToOrganizers(Builder $query, ?array $organizerIds): void
    {
        if ($organizerIds !== null) {
            $query->whereIn('organizer_id', $organizerIds);
        }
    }
}
