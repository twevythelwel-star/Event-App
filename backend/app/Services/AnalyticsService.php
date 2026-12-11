<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Event;
use App\Models\HostOperationalRule;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Ticket;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Analytics for the Live Event Command Center: sales trends, peak hours,
 * food-order forecasting and revenue tracking. All aggregates run as grouped
 * SQL queries (no N+1) and money stays in integer minor units per currency.
 */
class AnalyticsService
{
    /**
     * @return array<string, mixed>
     */
    public function eventAnalytics(Event $event): array
    {
        return [
            'event_id' => $event->id,
            'event_title' => $event->title,
            'generated_at' => now()->toIso8601String(),
            'sales' => $this->salesAnalytics($event),
            'peak_hours' => $this->peakHours($event),
            'food_forecast' => $this->foodForecast($event),
            'check_in_velocity' => $this->checkInVelocity($event),
            'demographics' => $this->demographics($event),
        ];
    }

    /**
     * Revenue and order-volume analytics grouped by currency and day.
     *
     * @return array<string, mixed>
     */
    private function salesAnalytics(Event $event): array
    {
        $orders = Order::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at');

        $totals = (clone $orders)
            ->whereIn('status', ['paid', 'confirmed', 'partially_refunded'])
            ->select('currency',
                DB::raw('SUM(total_minor) as gross_minor'),
                DB::raw('SUM(amount_paid_minor) as collected_minor'),
                DB::raw('SUM(refunded_minor) as refunded_minor'),
                DB::raw('COUNT(*) as orders'))
            ->groupBy('currency')->toBase()->get()
            ->map(fn ($r) => [
                'currency' => $r->currency ?: 'USD',
                'gross_minor' => (int) $r->gross_minor,
                'collected_minor' => (int) $r->collected_minor,
                'refunded_minor' => (int) $r->refunded_minor,
                'orders' => (int) $r->orders,
            ])->values()->all();

        // Ticket vs food revenue split via order_items line types.
        $split = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)
            ->whereNull('orders.deleted_at')
            ->whereIn('orders.status', ['paid', 'confirmed', 'partially_refunded'])
            ->where('order_items.line_type', '!=', OrderItem::PACKAGE)
            ->select(
                DB::raw("CASE WHEN order_items.ticket_tier_id IS NOT NULL OR order_items.line_type = 'ticket' OR order_items.category = 'Tickets' THEN 'tickets' ELSE 'food' END as bucket"),
                DB::raw('SUM(order_items.line_total_minor) as minor'),
                DB::raw('SUM(order_items.quantity) as units')
            )
            ->groupBy('bucket')->toBase()->get()
            ->mapWithKeys(fn ($r) => [$r->bucket => ['minor' => (int) $r->minor, 'units' => (int) $r->units]])
            ->all();

        // Orders per day for the sales trend sparkline.
        $daily = (clone $orders)
            ->select(DB::raw('DATE(created_at) as day'), DB::raw('COUNT(*) as orders'), DB::raw('SUM(total_minor) as minor'))
            ->groupBy('day')->orderBy('day')->toBase()->get()
            ->map(fn ($r) => ['day' => $r->day, 'orders' => (int) $r->orders, 'minor' => (int) $r->minor])
            ->all();

        return [
            'revenue_by_currency' => $totals,
            'ticket_food_split' => [
                'tickets' => $split['tickets'] ?? ['minor' => 0, 'units' => 0],
                'food' => $split['food'] ?? ['minor' => 0, 'units' => 0],
            ],
            'daily_orders' => $daily,
        ];
    }

    /**
     * Peak ordering hours (local server time) and peak check-in windows.
     *
     * @return array<string, mixed>
     */
    private function peakHours(Event $event): array
    {
        // Portable hour bucketing in PHP (works on SQLite tests and MySQL production alike).
        $orderHours = $this->bucketTimestampsByHour(
            Order::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at')->pluck('created_at')
        );

        $checkInHours = $this->bucketTimestampsByHour(
            Order::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at')->whereNotNull('checked_in_at')->pluck('checked_in_at')
        );

        return [
            'peak_order_hours' => $orderHours,
            'peak_check_in_hours' => $checkInHours,
        ];
    }

    /**
     * Food order forecasting: remaining portions, recent sales velocity and a
     * linear projection for the rest of the event window.
     *
     * @return array<string, mixed>
     */
    private function foodForecast(Event $event): array
    {
        $foodItems = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)
            ->whereNull('orders.deleted_at')
            ->whereIn('orders.status', ['paid', 'confirmed', 'partially_refunded'])
            ->whereNotNull('order_items.menu_item_id')
            ->where('order_items.line_type', '!=', OrderItem::PACKAGE)
            ->select(
                DB::raw('SUM(order_items.quantity) as ordered'),
                DB::raw('SUM(order_items.collected_quantity) as collected')
            )->first();

        $ordered = (int) ($foodItems->ordered ?? 0);
        $collected = (int) ($foodItems->collected ?? 0);
        $remaining = max(0, $ordered - $collected);

        // Velocity: food portions ordered in the last hour vs the hour before.
        $recent = $this->portionsOrderedBetween($event, now()->subHour(), now());
        $previous = $this->portionsOrderedBetween($event, now()->subHours(2), now()->subHour());
        $velocityPerHour = $recent;

        // Hours left in the event window (default 4h horizon when no end time is set).
        $hoursLeft = $event->ends_at
            ? max(0.5, now()->diffInMinutes($event->ends_at) / 60)
            : 4.0;

        $projectedAdditional = (int) round($velocityPerHour * $hoursLeft);

        $rule = HostOperationalRule::where('organizer_id', $event->organizer_id)->first();
        $bufferPercent = $rule->food_prep_buffer_percent ?? 10;

        return [
            'ordered_portions' => $ordered,
            'collected_portions' => $collected,
            'remaining_portions' => $remaining,
            'fulfillment_rate' => $ordered > 0 ? round($collected / $ordered * 100, 1) : 0,
            'portions_last_hour' => $recent,
            'portions_previous_hour' => $previous,
            'projected_portions' => $ordered + $projectedAdditional,
            'prep_target_with_buffer' => (int) ceil(($remaining + $projectedAdditional) * (100 + $bufferPercent) / 100),
            'buffer_percent' => $bufferPercent,
            'low_stock_items' => MenuItem::withoutGlobalScopes()
                ->where('event_id', $event->id)
                ->where('is_active', true)
                ->whereNotNull('available_stock')
                ->where('available_stock', '<=', 10)
                ->get(['id', 'name', 'available_stock'])
                ->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'stock' => (int) $m->available_stock])
                ->all(),
        ];
    }

    private function portionsOrderedBetween(Event $event, \DateTimeInterface $from, \DateTimeInterface $to): int
    {
        return (int) OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)
            ->whereNull('orders.deleted_at')
            ->whereBetween('orders.created_at', [$from, $to])
            ->whereNotNull('order_items.menu_item_id')
            ->where('order_items.line_type', '!=', OrderItem::PACKAGE)
            ->sum('order_items.quantity');
    }

    /**
     * Check-in velocity: admissions per 15-minute bucket for the live chart.
     *
     * @return array<string, mixed>
     */
    private function checkInVelocity(Event $event): array
    {
        // Count one timestamp per ticket, including older group credentials with no individual Ticket rows.
        $windowStart = now()->subHours(3);
        $timestamps = Ticket::query()
            ->whereNotNull('checked_in_at')->where('checked_in_at', '>=', $windowStart)
            ->whereHas('order', fn ($query) => $query->where('event_id', $event->id)->whereNull('deleted_at'))
            ->orderBy('checked_in_at')->limit(20000)->pluck('checked_in_at')->all();
        $legacyLines = OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)->whereNull('orders.deleted_at')
            ->whereNotNull('order_items.ticket_tier_id')->whereNotNull('orders.checked_in_at')
            ->where('orders.checked_in_at', '>=', $windowStart)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('tickets')
                ->whereColumn('tickets.order_item_id', 'order_items.id'))
            ->orderBy('orders.checked_in_at')->limit(20000)
            ->toBase()->get(['orders.checked_in_at', 'order_items.quantity']);
        foreach ($legacyLines as $line) {
            $remaining = 20000 - count($timestamps);
            if ($remaining <= 0) {
                break;
            }
            $timestamps = array_merge($timestamps, array_fill(0, min($remaining, (int) $line->quantity), $line->checked_in_at));
        }

        $counts = [];
        foreach ($timestamps as $ts) {
            $dt = Carbon::parse($ts);
            $bucket = $dt->format('Y-m-d\TH:i:').str_pad((string) (intdiv($dt->minute, 15) * 15), 2, '0', STR_PAD_LEFT);
            $counts[$bucket] = ($counts[$bucket] ?? 0) + 1;
        }
        ksort($counts);

        return [
            'window' => '3h',
            'buckets' => collect($counts)->map(fn ($scans, $bucket) => ['bucket' => $bucket, 'scans' => $scans])->values()->all(),
        ];
    }

    /**
     * @param  Collection<int, mixed>  $timestamps
     * @return array<int, array{hour: int, orders: int, scans: int}>
     */
    private function bucketTimestampsByHour($timestamps): array
    {
        $counts = [];
        foreach ($timestamps as $ts) {
            $hour = Carbon::parse($ts)->hour;
            $counts[$hour] = ($counts[$hour] ?? 0) + 1;
        }
        arsort($counts);

        return collect(array_slice($counts, 0, 5, true))
            ->map(fn ($count, $hour) => ['hour' => (int) $hour, 'orders' => (int) $count, 'scans' => (int) $count])
            ->values()->all();
    }

    /**
     * Attendee demographics: derived from order-level fields that actually exist
     * (order method, customer region when captured on the user profile).
     *
     * @return array<string, mixed>
     */
    private function demographics(Event $event): array
    {
        $methods = Order::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->whereNull('deleted_at')
            ->whereIn('status', ['paid', 'confirmed', 'partially_refunded'])
            ->select('method', DB::raw('COUNT(*) as orders'), DB::raw('COUNT(DISTINCT customer_phone) as guests'))
            ->groupBy('method')->toBase()->get()
            ->map(fn ($r) => ['method' => $r->method ?: 'other', 'orders' => (int) $r->orders, 'guests' => (int) $r->guests])
            ->all();

        return [
            'available' => true,
            'payment_methods' => $methods,
            'note' => 'Full demographic profiling requires attendee profile data; payment method mix shown.',
        ];
    }
}
