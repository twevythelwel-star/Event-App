<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Operational analytics: spots bottlenecks in payment verification, food
 * handover and staffing, and turns them into concrete suggestions. The
 * metrics are computed from live order/assignment data; the AI provider adds
 * an executive-summary narrative when available.
 */
final class OperationalAnalyzer
{
    private const PAID_STATUSES = ['paid', 'confirmed', 'partially_refunded'];

    private const PENDING_PAYMENT_STATUSES = ['payment_submitted', 'under_verification', 'pending_verification', 'awaiting_payment'];

    public function __construct(protected AICoPilotService $ai) {}

    /**
     * @return array<string, mixed>
     */
    public function analyze(Event $event): array
    {
        $orders = Order::withoutGlobalScopes()
            ->where('event_id', $event->id)->whereNull('deleted_at')
            ->get(['id', 'status', 'fulfillment_status', 'created_at', 'checked_in_at']);

        $insights = [];
        $bottlenecks = [];

        // --- Payment verification backlog ---------------------------------
        $pendingPayment = $orders->whereIn('status', self::PENDING_PAYMENT_STATUSES);
        $oldestPendingHours = $pendingPayment->min('created_at')
            ? Carbon::parse($pendingPayment->min('created_at'))->diffInHours(now()) : 0;
        if ($pendingPayment->count() > 0) {
            $insights[] = "{$pendingPayment->count()} order(s) are still waiting on payment verification".($oldestPendingHours >= 12 ? " — the oldest has waited {$oldestPendingHours}h, so clear the queue before doors." : '.');
            if ($oldestPendingHours >= 12) {
                $bottlenecks[] = ['area' => 'payments', 'severity' => 'high', 'detail' => "Payment verification backlog: {$pendingPayment->count()} orders, oldest {$oldestPendingHours}h old."];
            }
        }

        // --- Food handover throughput --------------------------------------
        $foodItems = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)->whereNull('orders.deleted_at')
            ->whereNotNull('order_items.menu_item_id')
            ->where('order_items.line_type', '!=', OrderItem::PACKAGE)
            ->get(['order_items.id', 'order_items.quantity', 'order_items.collected_quantity', 'order_items.handover_status']);

        $foodQty = (int) $foodItems->sum('quantity');
        $collectedQty = (int) $foodItems->sum('collected_quantity');
        $handoverRate = $foodQty > 0 ? round($collectedQty / $foodQty * 100, 1) : null;
        if ($foodQty > 0 && $handoverRate !== null && $handoverRate < 60 && $event->starts_at?->isPast() !== true && $event->starts_at?->isFuture()) {
            $insights[] = "Only {$handoverRate}% of food portions are marked collected — expect pickup queues; add a second pickup point or pre-portion orders.";
            $bottlenecks[] = ['area' => 'food_handover', 'severity' => 'medium', 'detail' => "Food collection at {$handoverRate}% with the event still ahead."];
        }

        // --- Check-in pace ---------------------------------------------------
        $checkedIn = $orders->whereNotNull('checked_in_at')->count();
        if ($checkedIn > 0 && $event->starts_at) {
            $window = max(0.25, Carbon::parse($orders->whereNotNull('checked_in_at')->min('checked_in_at'))->diffInMinutes($orders->whereNotNull('checked_in_at')->max('checked_in_at'), false) / 60);
            $ratePerHour = $window > 0 ? round($checkedIn / $window, 1) : null;
            $insights[] = "Check-ins are running at ~{$ratePerHour}/hour across {$window}h of operation.";
        }

        // --- Staffing ---------------------------------------------------------
        $staffing = $this->staffing($event);
        foreach ($staffing['insights'] as $line) {
            $insights[] = $line;
        }
        foreach ($staffing['bottlenecks'] as $b) {
            $bottlenecks[] = $b;
        }

        // --- Prep forecast ----------------------------------------------------
        $prep = $this->prepNeeds($event, $foodItems);

        $result = [
            'event_id' => $event->id,
            'generated_at' => now()->toIso8601String(),
            'orders_total' => $orders->count(),
            'orders_paid' => $orders->whereIn('status', self::PAID_STATUSES)->count(),
            'pending_verification' => $pendingPayment->count(),
            'food' => [
                'portions_ordered' => $foodQty,
                'portions_collected' => $collectedQty,
                'handover_rate_pct' => $handoverRate,
                'prep_recommendation' => $prep,
            ],
            'staffing' => $staffing['summary'],
            'bottlenecks' => $bottlenecks,
            'insights' => $insights !== [] ? $insights : ['Not enough order activity yet to surface operational insights — check back once sales start.'],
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

    /**
     * @return array{summary: array<string, mixed>, insights: array<int, string>, bottlenecks: array<int, array<string, mixed>>}
     */
    private function staffing(Event $event): array
    {
        try {
            $assignments = EventWorkerAssignment::withoutGlobalScopes()
                ->where('event_id', $event->id)->whereNull('revoked_at')->get();
        } catch (\Throwable) {
            $assignments = collect();
        }

        $byStation = $assignments->groupBy(fn ($a) => $a->station_assignment ?: 'unassigned')->map->count();
        $summary = [
            'active_assignments' => $assignments->count(),
            'by_station' => $byStation->all(),
        ];
        $insights = [];
        $bottlenecks = [];

        if ($assignments->count() === 0 && ($event->expected_attendance ?? 0) >= 100) {
            $insights[] = 'No staff are assigned yet for an event expecting '.$event->expected_attendance.' guests — assign verification and food staff before publishing.';
            $bottlenecks[] = ['area' => 'staffing', 'severity' => 'high', 'detail' => 'Event has no assigned workers.'];
        }
        if ($byStation->count() > 0) {
            $weakest = $byStation->sort()->keys()->first();
            $summary['thinnest_station'] = $weakest;
            if ($byStation->min() <= 1 && $assignments->count() < 4) {
                $insights[] = "Staffing is thin at \"{$weakest}\" — consider assigning a float to cover peak windows.";
                $bottlenecks[] = ['area' => 'staffing', 'severity' => 'medium', 'detail' => "Station \"{$weakest}\" has {$byStation->min()} assigned worker(s)."];
            }
        }

        return ['summary' => $summary, 'insights' => $insights, 'bottlenecks' => $bottlenecks];
    }

    /**
     * @param  Collection<int, OrderItem>  $foodItems
     * @return array<string, mixed>
     */
    private function prepNeeds(Event $event, $foodItems): array
    {
        $byItem = $foodItems->groupBy('name')->map(fn ($rows) => [
            'portions' => (int) $rows->sum('quantity'),
            'collected' => (int) $rows->sum('collected_quantity'),
        ])->sortByDesc('portions')->take(10)->all();

        $attendance = (int) ($event->expected_attendance ?? 0);
        $remaining = max(0, (int) $foodItems->sum('quantity') - (int) $foodItems->sum('collected_quantity'));

        return [
            'top_items' => $byItem,
            'remaining_to_prepare' => $remaining,
            'prep_note' => $remaining > 0
                ? "Prepare {$remaining} portion(s) before the next service window; stage them by station to cut handover time."
                : 'All ordered portions are collected — prep looks covered.',
            'expected_attendance' => $attendance > 0 ? $attendance : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $analysis
     */
    private function aiNarrative(Event $event, array $analysis): ?string
    {
        if (! $this->ai->available()) {
            return null;
        }

        return $this->ai->complete('operations_insights',
            'You are an operations analyst for live events. Given operational metrics, write a short executive summary (3-5 sentences) naming the top bottleneck and the best resource-allocation move. Plain language, no jargon.',
            json_encode([
                'event' => $event->only(['title', 'category', 'date_str']),
                'metrics' => [
                    'orders' => $analysis['orders_total'],
                    'pending_verification' => $analysis['pending_verification'],
                    'food' => $analysis['food'],
                    'staffing' => $analysis['staffing'],
                    'bottlenecks' => $analysis['bottlenecks'],
                ],
            ]),
            ['max_tokens' => 400, 'temperature' => 0.4]);
    }
}
