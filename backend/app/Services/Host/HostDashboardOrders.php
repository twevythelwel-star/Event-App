<?php

declare(strict_types=1);

namespace App\Services\Host;

use App\Models\CashPayment;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The orders and cash behind the host dashboard, read the way the dashboard uses them: totals are added up by the
 * database, and only the orders the page lists are loaded. A host's whole order history is never loaded at once.
 *
 * Every query starts from the same organizer filter (HostDashboardScope decided which organizers are visible); the
 * tenant global scope is bypassed because a multi-organizer host has no single tenant context.
 *
 * A reporting period is a start time ($since); null means all time.
 *
 * @phpstan-type OrderGroup object{event_id: ?string, currency: ?string, status: ?string, method: ?string, orders: int, total_minor: int, paid_minor: int, refunded_minor: int, open_minor: int, latest_at: ?string}&\stdClass
 * @phpstan-type SettledLine object{event_id: string, ticket_tier_id: ?string, name: ?string, category: ?string, line_type: ?string, quantity: int, collected: int, latest_at: ?string}&\stdClass
 * @phpstan-type CashTotal object{currency: ?string, amount_minor: int, latest_at: ?string}&\stdClass
 */
final readonly class HostDashboardOrders
{
    /**
     * @param  list<string>|null  $organizerIds  null means every organizer (system administrators only)
     */
    public function __construct(private ?array $organizerIds) {}

    /** @return Builder<Order> live (not deleted) orders of the scope's organizers */
    public function query(?Carbon $since = null): Builder
    {
        $query = Order::withoutGlobalScopes()->whereNull('orders.deleted_at');
        if ($this->organizerIds !== null) {
            $query->whereIn('orders.organizer_id', $this->organizerIds);
        }
        if ($since !== null) {
            $query->where('orders.created_at', '>=', $since);
        }

        return $query;
    }

    /**
     * Order totals per event, currency, status and payment method. Amounts are sums of minor units; open_minor is
     * what is still owed, counted per order (an overpaid order does not offset another's balance); latest_at is the
     * newest order in the group, which keeps "first seen, newest first" orderings.
     *
     * @return Collection<int, OrderGroup>
     */
    public function groups(?Carbon $since): Collection
    {
        $owed = 'COALESCE(total_minor, 0) - COALESCE(amount_paid_minor, 0)';

        return $this->query($since)
            ->groupBy('event_id', 'currency', 'status', 'method')
            ->selectRaw('event_id, currency, status, method, COUNT(*) as orders,'
                .' COALESCE(SUM(total_minor), 0) as total_minor,'
                .' COALESCE(SUM(amount_paid_minor), 0) as paid_minor,'
                .' COALESCE(SUM(refunded_minor), 0) as refunded_minor,'
                ." COALESCE(SUM(CASE WHEN {$owed} > 0 THEN {$owed} ELSE 0 END), 0) as open_minor,"
                .' MAX(created_at) as latest_at')
            ->toBase()
            ->get()
            ->map(fn (object $row): object => (object) [
                'event_id' => self::text($row->event_id),
                'currency' => self::text($row->currency),
                'status' => self::text($row->status),
                'method' => self::text($row->method),
                'orders' => (int) $row->orders,
                'total_minor' => (int) $row->total_minor,
                'paid_minor' => (int) $row->paid_minor,
                'refunded_minor' => (int) $row->refunded_minor,
                'open_minor' => (int) $row->open_minor,
                'latest_at' => self::text($row->latest_at),
            ]);
    }

    /** @return array<string, int> how many orders are in each status, all time */
    public function statusCounts(): array
    {
        return $this->query()->groupBy('status')->selectRaw('status, COUNT(*) as orders')->toBase()->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->status => (int) $row->orders])
            ->all();
    }

    /** Orders checked in at the gate during the period. */
    public function checkedInCount(?Carbon $since): int
    {
        $query = $this->query()->whereNotNull('checked_in_at');
        if ($since !== null) {
            $query->where('checked_in_at', '>=', $since);
        }

        return $query->count();
    }

    /**
     * The lines of settled orders placed in the period, added up per event and per kind of line (ticket type,
     * name, category, line type). latest_at is the newest order with such a line.
     *
     * @param  list<string>  $settledStatuses
     * @return Collection<int, SettledLine>
     */
    public function settledLines(?Carbon $since, array $settledStatuses): Collection
    {
        return OrderItem::query()
            ->joinSub($this->query($since)->whereIn('status', $settledStatuses)->select('id', 'event_id', 'created_at'), 'settled', 'settled.id', '=', 'order_items.order_id')
            ->groupBy('settled.event_id', 'order_items.ticket_tier_id', 'order_items.name', 'order_items.category', 'order_items.line_type')
            ->selectRaw('settled.event_id as event_id, order_items.ticket_tier_id as ticket_tier_id, order_items.name as name,'
                .' order_items.category as category, order_items.line_type as line_type,'
                .' COALESCE(SUM(order_items.quantity), 0) as quantity, COALESCE(SUM(order_items.collected_quantity), 0) as collected,'
                .' MAX(settled.created_at) as latest_at')
            ->toBase()
            ->get()
            ->map(fn (object $row): object => (object) [
                'event_id' => (string) $row->event_id,
                'ticket_tier_id' => self::text($row->ticket_tier_id),
                'name' => self::text($row->name),
                'category' => self::text($row->category),
                'line_type' => self::text($row->line_type),
                'quantity' => (int) $row->quantity,
                'collected' => (int) $row->collected,
                'latest_at' => self::text($row->latest_at),
            ]);
    }

    /** @return EloquentCollection<int, Order> the $limit newest orders, newest first */
    public function newest(int $limit): EloquentCollection
    {
        return $this->query()->orderByDesc('created_at')->limit($limit)->get();
    }

    /**
     * @param  list<string>  $statuses
     * @return EloquentCollection<int, Order> every order in $statuses, oldest first
     */
    public function inStatuses(array $statuses): EloquentCollection
    {
        return $this->query()->whereIn('status', $statuses)->orderBy('created_at')->orderBy('id')->get();
    }

    /** @return EloquentCollection<int, Order> the $limit most recently checked-in orders */
    public function latestCheckIns(int $limit): EloquentCollection
    {
        return $this->query()->whereNotNull('checked_in_at')->orderByDesc('checked_in_at')->limit($limit)->get();
    }

    /** @return Builder<Order> the ids of the scope's orders (all time, or in $currency in the period), for subqueries */
    public function ids(?Carbon $since = null, ?string $currency = null): Builder
    {
        return $this->query($since)
            ->when($currency !== null, fn (Builder $query) => $query->where('currency', $currency))
            ->select('orders.id');
    }

    /**
     * Cash recorded at the scope's events in the period, per currency (latest_at: newest receipt).
     *
     * @return Collection<int, CashTotal>
     */
    public function cashTotals(?Carbon $since): Collection
    {
        $query = CashPayment::withoutGlobalScopes();
        if ($this->organizerIds !== null) {
            $query->whereIn('organizer_id', $this->organizerIds);
        }
        if ($since !== null) {
            $query->where('created_at', '>=', $since);
        }

        return $query->groupBy('currency')
            ->selectRaw('currency, COALESCE(SUM(amount_minor), 0) as amount_minor, MAX(created_at) as latest_at')
            ->toBase()
            ->get()
            ->map(fn (object $row): object => (object) [
                'currency' => self::text($row->currency),
                'amount_minor' => (int) $row->amount_minor,
                'latest_at' => self::text($row->latest_at),
            ]);
    }

    /** A column read from a raw row, as text (null stays null). */
    private static function text(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
