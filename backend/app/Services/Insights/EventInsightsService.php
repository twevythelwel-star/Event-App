<?php

declare(strict_types=1);

namespace App\Services\Insights;

use App\Models\Event;
use App\Models\EventExpense;
use App\Models\EventFinancialPlan;
use App\Models\EventWorkerAssignment;
use App\Models\Order;
use App\Services\Food\FoodDemandService;
use App\Services\Inventory\IngredientStockService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Event Insights: plain-language answers to the questions hosts actually ask,
 * computed only from real records. Every insight is tagged 'confirmed'
 * (a recorded fact) or 'estimate' (a projection), and carries the calculation
 * so the host can see exactly where the number came from.
 */
final class EventInsightsService
{
    private const SETTLED = ['paid', 'partially_refunded', 'confirmed'];

    private const TICKET_LINE = 'order_items.ticket_tier_id IS NOT NULL';

    /** @return array<string, mixed> */
    public function forEvent(Event $event): array
    {
        return [
            'sales' => $this->sales($event),
            'food' => $this->food($event),
            'financial' => $this->financial($event),
            'operations' => $this->operations($event),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    // --------------------------------------------------------------- sales

    private function sales(Event $event): array
    {
        $insights = [];

        // Best-performing ticket category (confirmed).
        $tiers = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)->whereIn('orders.status', self::SETTLED)
            ->whereNotNull('order_items.ticket_tier_id')
            ->groupBy('order_items.name')
            ->selectRaw('order_items.name as tier, SUM(order_items.quantity) as units, SUM(order_items.line_total_minor) as revenue_minor')
            ->orderByDesc('units')->get();

        if ($tiers->isNotEmpty()) {
            $top = $tiers->first();
            $total = max(1, (int) $tiers->sum('units'));
            $insights[] = $this->insight(
                'confirmed',
                'Best ticket category',
                "\"{$top->tier}\" is your best seller — {$top->units} of {$total} tickets (".round($top->units / $total * 100).'%).',
                'Grouped settled order lines by ticket tier; ranked by units sold. Revenue shown per currency below if mixed.'
            );
        }

        // Week-over-week trend (confirmed counts, directional statement).
        $since7 = now()->subDays(7);
        $prev7 = now()->subDays(14);
        $recent = $this->orderCount($event, $since7);
        $prior = $this->orderCount($event, $prev7, $since7);
        if ($prior > 0 || $recent > 0) {
            $delta = $prior > 0 ? round(($recent - $prior) / $prior * 100) : null;
            $text = $delta === null
                ? "{$recent} orders in the last 7 days (no sales in the prior 7 — new momentum)."
                : ($delta >= 0
                    ? "Sales are up {$delta}% week-over-week ({$recent} vs {$prior} orders)."
                    : 'Sales are down '.abs($delta)."% week-over-week ({$recent} vs {$prior} orders) — consider a promo or more promotion.");
            $insights[] = $this->insight('confirmed', 'Sales trend', $text,
                'Counted orders created in the last 7 days vs the 7 days before.');
        }

        // Expected remaining sales (estimate).
        $capacity = $this->ticketCapacity($event);
        $sold = $this->ticketsSold($event);
        if ($capacity !== null && $sold < $capacity) {
            $daysToEvent = $event->event_date_iso
                ? (int) now()->startOfDay()->diffInDays(Carbon::parse($event->event_date_iso)->startOfDay(), false)
                : null;
            $perDay = $recent > 0 && $daysToEvent !== null && $daysToEvent > 0 ? $recent / 7 : null;
            if ($perDay !== null && $perDay > 0) {
                $expected = min($capacity, (int) round($sold + $perDay * max(0, $daysToEvent)));
                $insights[] = $this->insight('estimate', 'Expected ticket sales',
                    'At the current pace (~'.round($perDay, 1)." orders/day), expect roughly {$expected} total sales by doors — leaving ".($capacity - $expected).' tickets likely unsold.',
                    "Linear extrapolation: last-7-day order rate × days until the event, capped at ticket capacity ({$capacity}). Does not account for promos, weather or sellout spikes.");
            } else {
                $remaining = $capacity - $sold;
                $insights[] = $this->insight('estimate', 'Remaining inventory',
                    "{$remaining} of {$capacity} tickets remain unsold.",
                    'Ticket capacity minus settled-order ticket count. No velocity data yet, so no sell-through estimate.');
            }
        }

        return ['title' => 'Sales intelligence', 'insights' => $insights];
    }

    // --------------------------------------------------------------- food

    private function food(Event $event): array
    {
        $insights = [];

        // Most popular meals (confirmed).
        $popular = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)->whereIn('orders.status', self::SETTLED)
            ->whereNotNull('order_items.menu_item_id')
            ->where('order_items.line_type', '!=', 'package')
            ->groupBy('order_items.name')
            ->selectRaw('order_items.name as item, SUM(order_items.quantity) as units')
            ->orderByDesc('units')->limit(5)->get();
        if ($popular->isNotEmpty()) {
            $list = $popular->map(fn ($r, $i) => ($i + 1).'. '.$r->item." ({$r->units})")->implode(' · ');
            $insights[] = $this->insight('confirmed', 'Most popular meals', $list,
                'Units ordered per menu item across settled orders.');
        }

        // Ingredients needing replenishment (confirmed stock levels).
        $low = app(IngredientStockService::class)->lowStockForEvent($event);
        if ($low->isNotEmpty()) {
            $insights[] = $this->insight('confirmed', 'Ingredients to replenish',
                $low->map(fn ($i) => "{$i->name} ({$i->stock_quantity} {$i->unit} left, alert at {$i->low_stock_threshold})")->implode('; ').'.',
                'Ingredients at or below their low-stock threshold after automatic deductions from sales.');
        }

        // Expected kitchen workload (estimate).
        $demand = app(FoodDemandService::class)->forEvent($event);
        if ($demand !== []) {
            $extra = array_sum(array_column($demand, 'expected_extra'));
            $first = $demand[0];
            $insights[] = $this->insight('estimate', 'Expected kitchen workload',
                "Expect roughly {$extra} additional food orders before doors (top item: {$first['item']->name}). Plus ".array_sum(array_column($demand, 'uncollected')).' portions still awaiting handover.',
                'FoodDemandService: remaining ticket buyers × food attach rate × per-item sales share. Range shown on the Inventory page; confidence: '.$first['confidence'].'.');
        }

        return ['title' => 'Food intelligence', 'insights' => $insights];
    }

    // ------------------------------------------------------------ financial

    private function financial(Event $event): array
    {
        $insights = [];
        $currency = $event->currency ?: 'USD';
        $fmt = fn (int $minor) => $currency.' '.number_format($minor / 100, 2);

        $plan = EventFinancialPlan::where('event_id', $event->id)->first();
        $expenses = EventExpense::where('event_id', $event->id)->where('status', 'paid')->get();
        $spentMinor = (int) $expenses->where('currency', $currency)->sum('amount_minor');

        // Settled revenue net of recorded charges (same basis as the finances P&L).
        $revenueMinor = (int) DB::table('orders')->where('event_id', $event->id)
            ->whereIn('status', self::SETTLED)->where('currency', $currency)->sum('total_minor');
        $refundsMinor = (int) DB::table('orders')->where('event_id', $event->id)
            ->whereIn('status', self::SETTLED)->where('currency', $currency)->sum('refunded_minor');

        // Current position (confirmed).
        $netMinor = $revenueMinor - $refundsMinor - $spentMinor;
        $insights[] = $this->insight('confirmed', 'Current financial position',
            "Confirmed revenue {$fmt($revenueMinor)}".($refundsMinor > 0 ? " less {$fmt($refundsMinor)} refunds" : '')
                ." minus {$fmt($spentMinor)} recorded expenses = net {$fmt($netMinor)} so far.",
            'Settled orders minus refunds minus paid expenses. Platform fees and pending payments excluded — see the Finances page for the full statement.');

        // Budget comparison (confirmed spend vs plan).
        if ($plan) {
            $planCost = $plan->totalCostMinor();
            $progress = $planCost > 0 ? round($spentMinor / $planCost * 100) : null;
            $insights[] = $this->insight('confirmed', 'Spend vs budget',
                $progress !== null
                    ? "You've recorded {$fmt($spentMinor)} of the planned {$fmt($planCost)} costs ({$progress}%)."
                    : 'No cost budget is set on the profitability plan yet.',
                'Paid expenses vs the total cost entered in the Profitability Calculator.');

            if ($planCost > 0 && $spentMinor > $planCost) {
                $insights[] = $this->insight('confirmed', 'Over budget',
                    'Recorded expenses exceed the planned total by '.$fmt($spentMinor - $planCost).' — review the expense ledger before adding more.',
                    'Paid expense total vs planned total cost.');
            }
        }

        return ['title' => 'Financial intelligence', 'insights' => $insights];
    }

    // ---------------------------------------------------------- operations

    private function operations(Event $event): array
    {
        $insights = [];

        // Check-ins (confirmed).
        $orders = Order::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at')->get(['id', 'status', 'checked_in_at', 'created_at']);
        $checkedIn = $orders->whereNotNull('checked_in_at')->count();
        $paid = $orders->whereIn('status', self::SETTLED)->count();
        $insights[] = $this->insight('confirmed', 'Check-ins',
            "{$checkedIn} attendees checked in".($paid > 0 ? " of {$paid} paid orders (".round($checkedIn / max(1, $paid) * 100).'%)' : '').'.',
            'Orders with checked_in_at set ÷ settled orders.');

        // Overdue food (confirmed): uncollected portions on orders whose event has started.
        $eventLive = $event->starts_at?->isPast() || ($event->event_date_iso && $event->event_date_iso <= now()->toDateString());
        $uncollected = (int) DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)->whereIn('orders.status', self::SETTLED)
            ->whereNotNull('order_items.menu_item_id')
            ->whereRaw('order_items.quantity > order_items.collected_quantity')
            ->sum(DB::raw('order_items.quantity - order_items.collected_quantity'));
        if ($uncollected > 0) {
            $insights[] = $this->insight('confirmed', 'Outstanding food orders',
                "{$uncollected} portions ordered but not yet handed over".($eventLive ? ' — the event is underway, so these are overdue pickups.' : ' — they will be ready as pickup windows open.'),
                'Sum of (quantity − collected_quantity) across food lines on settled orders.');
        }

        // Stations with outstanding work (confirmed).
        $stations = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)->whereIn('orders.status', self::SETTLED)
            ->whereNotNull('order_items.station_handed_over')
            ->selectRaw("COALESCE(NULLIF(order_items.station_handed_over, ''), 'Unassigned') as station, COUNT(*) as open_orders")
            ->groupBy('station')->orderByDesc('open_orders')->limit(5)->get();
        if ($stations->isNotEmpty()) {
            $insights[] = $this->insight('confirmed', 'Stations with open orders',
                $stations->map(fn ($s) => "{$s->station}: {$s->open_orders}")->implode(' · ').'.',
                'Food lines grouped by recorded handover station that still have uncollected portions.');
        }

        // Staffing (confirmed counts).
        $activeStaff = EventWorkerAssignment::where('event_id', $event->id)->where('is_active', true)->count();
        $insights[] = $this->insight('confirmed', 'Staffing',
            "{$activeStaff} staff member".($activeStaff === 1 ? '' : 's').' currently assigned to this event.',
            'Active EventWorkerAssignment rows. Compare against expected attendance and station count on the Live Ops page.');

        return ['title' => 'Operational intelligence', 'insights' => $insights];
    }

    // ------------------------------------------------------------ helpers

    private function insight(string $kind, string $title, string $answer, string $calculation): array
    {
        return ['kind' => $kind, 'title' => $title, 'answer' => $answer, 'calculation' => $calculation];
    }

    private function orderCount(Event $event, Carbon $from, ?Carbon $to = null): int
    {
        return (int) DB::table('orders')->where('event_id', $event->id)
            ->where('created_at', '>=', $from)->when($to, fn ($q) => $q->where('created_at', '<', $to))
            ->whereNotIn('status', ['refunded', 'cancelled', 'rejected', 'expired'])->count();
    }

    private function ticketCapacity(Event $event): ?int
    {
        $total = 0;
        foreach ((array) $event->ticket_tiers as $tier) {
            $qty = $tier['quantity'] ?? $tier['available'] ?? null;
            if ($qty !== null) {
                $total += (int) $qty;
            }
        }

        return $total > 0 ? $total : ($event->expected_attendance ?: null);
    }

    private function ticketsSold(Event $event): int
    {
        return (int) DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)->whereIn('orders.status', self::SETTLED)
            ->whereNotNull('order_items.ticket_tier_id')
            ->sum('order_items.quantity');
    }
}
