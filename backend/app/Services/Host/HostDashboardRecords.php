<?php

declare(strict_types=1);

namespace App\Services\Host;

use App\Models\CashPayment;
use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\HostOperationalRule;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The records the host dashboard is built from, loaded once for a scope.
 *
 * The scope already decided which organizers are visible, so the tenant global scope is bypassed and the
 * organizer filter is applied explicitly (a multi-organizer host has no single tenant context).
 */
final readonly class HostDashboardRecords
{
    /**
     * @param  Collection<int, Event>  $events  newest first
     * @param  Collection<int, Order>  $orders  newest first
     * @param  Collection<int, CashPayment>  $cashPayments  newest first
     * @param  Collection<int, EventWorkerAssignment>  $workers
     */
    public function __construct(
        public Collection $events,
        public Collection $orders,
        public Collection $cashPayments,
        public Collection $workers,
        public ?HostOperationalRule $operationalRule,
    ) {}

    public static function load(HostDashboardScope $scope): self
    {
        $events = Event::withoutGlobalScopes()->whereNull('deleted_at');
        $orders = Order::withoutGlobalScopes()->whereNull('deleted_at');
        $cashPayments = CashPayment::withoutGlobalScopes();
        $workers = EventWorkerAssignment::withoutGlobalScopes();

        foreach ([$events, $orders, $cashPayments, $workers] as $query) {
            self::restrictToOrganizers($query, $scope->organizerIds);
        }

        return new self(
            $events->orderByDesc('created_at')->get(),
            $orders->orderByDesc('created_at')->get(),
            $cashPayments->orderByDesc('created_at')->get(),
            $workers->with('user')->get(),
            $scope->tenantId ? HostOperationalRule::where('organizer_id', $scope->tenantId)->first() : null,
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
