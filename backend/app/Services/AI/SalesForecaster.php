<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Models\Event;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Sales forecasting: projects ticket and food demand from the event's own
 * order history, finds peak sales windows and recommends pricing moves.
 * The statistical engine is deterministic; the AI provider, when available,
 * adds a plain-language narrative on top.
 */
final class SalesForecaster
{
    private const PAID_STATUSES = ['paid', 'confirmed', 'partially_refunded'];

    public function __construct(protected AICoPilotService $ai) {}

    /**
     * @return array<string, mixed>
     */
    public function forecast(Event $event): array
    {
        $base = Order::withoutGlobalScopes()
            ->where('event_id', $event->id)->whereNull('deleted_at')
            ->whereIn('status', self::PAID_STATUSES);

        $ticketsSold = (int) OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)->whereNull('orders.deleted_at')
            ->whereIn('orders.status', self::PAID_STATUSES)
            ->whereNotNull('order_items.ticket_tier_id')
            ->sum('order_items.quantity');

        $foodSold = (int) OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)->whereNull('orders.deleted_at')
            ->whereIn('orders.status', self::PAID_STATUSES)
            ->whereNotNull('order_items.menu_item_id')
            ->where('order_items.line_type', '!=', OrderItem::PACKAGE)
            ->sum('order_items.quantity');

        $capacity = $this->capacity($event);
        $hoursToEvent = $event->starts_at ? max(0.25, now()->diffInHours($event->starts_at, false)) : null;
        $orders = (clone $base)->get(['id', 'created_at', 'status', 'total_minor', 'currency']);

        $velocity = $this->salesVelocity($orders);
        $peakPeriods = $this->peakPeriods($orders);
        $projection = $this->project($ticketsSold, $capacity, $velocity, $hoursToEvent);

        $result = [
            'event_id' => $event->id,
            'generated_at' => now()->toIso8601String(),
            'tickets' => [
                'sold' => $ticketsSold,
                'capacity_estimate' => $capacity,
                'sell_through_pct' => $capacity !== null ? round($ticketsSold / $capacity * 100, 1) : null,
                'projected_final' => $projection['tickets'],
            ],
            'food' => [
                'portions_sold' => $foodSold,
                'projected_portions' => $this->projectFood($foodSold, $ticketsSold, $projection['tickets'], $event),
                'peak_prep_window' => $peakPeriods['food_prep_window'] ?? null,
            ],
            'sales_velocity' => $velocity,
            'peak_periods' => $peakPeriods['periods'],
            'pricing_recommendations' => $this->pricingRecommendations($event, $projection, $ticketsSold, $capacity, $velocity),
            'ai_narrative' => null,
            'ai_enhanced' => false,
        ];

        $narrative = $this->aiNarrative($event, $result);
        if ($narrative !== null) {
            $result['ai_narrative'] = $narrative;
            $result['ai_enhanced'] = true;
        }

        return $result;
    }

    private function capacity(Event $event): ?int
    {
        // Expected attendance is the host's own capacity hint; fall back to tier limits if present.
        $expected = (int) ($event->expected_attendance ?? 0);
        if ($expected > 0) {
            return $expected;
        }
        $tiers = $event->ticket_tiers;
        if (is_array($tiers) && $tiers !== []) {
            $total = 0;
            foreach ($tiers as $tier) {
                $total += (int) ($tier['quantity'] ?? $tier['capacity'] ?? $tier['limit'] ?? 0);
            }
            if ($total > 0) {
                return $total;
            }
        }

        return null;
    }

    /**
     * Orders per hour over the last 7 days (or since the event's sales opened).
     *
     * @param  Collection<int, Order>  $orders
     * @return array<string, mixed>
     */
    private function salesVelocity($orders): array
    {
        $recent = $orders->filter(fn ($o) => $o->created_at->greaterThan(now()->subDays(7)));
        $perDay = $recent->groupBy(fn ($o) => $o->created_at->toDateString())
            ->map->count()->sortKeys();
        $last24 = $recent->filter(fn ($o) => $o->created_at->greaterThan(now()->subDay()))->count();
        $avgPerDay = $perDay->avg() ?? 0.0;

        return [
            'orders_last_24h' => $last24,
            'orders_last_7d' => $recent->count(),
            'avg_orders_per_day' => round((float) $avgPerDay, 1),
            'sales_by_day' => $perDay->map(fn ($n) => (int) $n)->all(),
            'trend' => $perDay->count() >= 2 && $perDay->last() > ($perDay->slice(0, -1)->avg() ?: 1) ? 'accelerating' : 'steady',
        ];
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return array{periods: array<int, array<string, mixed>>, food_prep_window: ?string}
     */
    private function peakPeriods($orders): array
    {
        $byHour = $orders->groupBy(fn ($o) => $o->created_at->format('Y-m-d H').':00')
            ->map->count()->sortKeys();
        $top = $byHour->sortDesc()->take(3)->map(fn ($count, $hour) => [
            'hour_utc' => $hour,
            'orders' => (int) $count,
        ])->values()->all();

        // Food prep should land before the biggest sales hours: shift back ~2h.
        $prepWindow = null;
        if ($top !== []) {
            $peak = Carbon::parse($top[0]['hour_utc']);
            $prepWindow = $peak->copy()->subHours(2)->format('Y-m-d H:i').' – '.$peak->copy()->subHour()->format('H:i').' UTC';
        }

        return ['periods' => $top, 'food_prep_window' => $prepWindow];
    }

    /**
     * @return array{tickets: int, confidence: string}
     */
    private function project(int $sold, ?int $capacity, array $velocity, ?float $hoursToEvent): array
    {
        if ($capacity !== null && $sold >= $capacity) {
            return ['tickets' => $capacity, 'confidence' => 'capped'];
        }
        if ($hoursToEvent !== null && $hoursToEvent > 0 && $velocity['orders_last_7d'] > 0) {
            // Linear extrapolation from recent velocity, capped at capacity.
            $ordersPerHour = max(0.1, $velocity['orders_last_7d'] / (7 * 24));
            $projected = (int) round($sold + $ordersPerHour * $hoursToEvent);
            if ($capacity !== null) {
                $projected = min($projected, $capacity);
            }

            return ['tickets' => max($sold, $projected), 'confidence' => 'velocity'];
        }
        if ($capacity !== null) {
            // No sales yet: assume a typical sell-through curve.
            return ['tickets' => (int) round($capacity * 0.6), 'confidence' => 'heuristic'];
        }

        return ['tickets' => $sold, 'confidence' => 'insufficient_data'];
    }

    private function projectFood(int $sold, int $ticketsSold, int $projectedTickets, Event $event): int
    {
        // Typical food attach rate for community events: ~35% of attendees order food.
        $attendance = $event->expected_attendance ?: $projectedTickets;
        $attachRate = $ticketsSold > 0 ? min(0.8, $sold / max(1, $ticketsSold) * 1.15) : 0.35;
        $projected = (int) round($attendance * $attachRate);

        return max($sold, $projected);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function pricingRecommendations(Event $event, array $projection, int $sold, ?int $capacity, array $velocity): array
    {
        $rec = [];
        if ($capacity !== null && $sold >= $capacity * 0.85 && ($velocity['trend'] ?? '') === 'accelerating') {
            $rec[] = ['action' => 'raise_price', 'detail' => 'Sales are tracking to sell out early — consider raising the general-admission price ~10% or releasing a premium tier.'];
        }
        if ($capacity !== null && $sold < $capacity * 0.3 && ($event->starts_at?->isFuture() ?? false)) {
            $rec[] = ['action' => 'promo', 'detail' => 'Sell-through is slow with time remaining — launch a flash discount code or an early-bird extension.'];
        }
        if (($velocity['orders_last_24h'] ?? 0) === 0 && ($event->starts_at?->isFuture() ?? false)) {
            $rec[] = ['action' => 'promote', 'detail' => 'No sales in the last 24 hours — push the event link on social channels or partner with a local group.'];
        }
        if ($rec === []) {
            $rec[] = ['action' => 'hold', 'detail' => 'Sales pace looks healthy — hold current pricing and keep promoting.'];
        }

        return $rec;
    }

    /**
     * @param  array<string, mixed>  $forecast
     */
    private function aiNarrative(Event $event, array $forecast): ?string
    {
        if (! $this->ai->available()) {
            return null;
        }

        return $this->ai->complete('sales_forecast',
            'You are a ticketing analyst for community events. Given a sales forecast, write 3-4 plain-language sentences: what the numbers say, the biggest risk, and the single most useful action. No jargon.',
            json_encode([
                'event' => $event->only(['title', 'category', 'date_str', 'expected_attendance']),
                'forecast' => [
                    'tickets_sold' => $forecast['tickets']['sold'],
                    'projected_final' => $forecast['tickets']['projected_final'],
                    'capacity' => $forecast['tickets']['capacity_estimate'],
                    'velocity' => $forecast['sales_velocity'],
                    'food_portions_projected' => $forecast['food']['projected_portions'],
                ],
            ]),
            ['max_tokens' => 350, 'temperature' => 0.4]);
    }
}
