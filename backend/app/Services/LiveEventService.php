<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\CapacityThresholdReached;
use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\HostOperationalRule;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Models\VenueArea;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Live Event Command Center aggregation: admission counter, food status board,
 * sales totals and capacity tracking for a single event. Results are cached for a
 * few seconds so polling dashboards stay cheap; the cache is busted whenever a
 * scan, fulfillment change or payment change is recorded.
 *
 * Real-time delivery: AdmissionScanned / FoodOrderStatusChanged / CapacityThresholdReached
 * events broadcast on the `live.event.{id}` channel when a broadcast driver is configured;
 * otherwise clients poll the snapshot endpoint (see LiveDashboardController).
 */
class LiveEventService
{
    /** Seconds a snapshot stays cached — short enough to feel live, long enough to absorb polling. */
    private const SNAPSHOT_TTL = 5;

    private const OVERVIEW_TTL = 10;

    public function __construct(
        protected AlertService $alerts,
    ) {}

    public static function cacheKey(string $eventId): string
    {
        return 'live.event.snapshot.'.$eventId;
    }

    /**
     * Drop cached live data for an event (call after any mutation that changes the board).
     */
    public static function forget(Event|string $event): void
    {
        $id = $event instanceof Event ? (string) $event->id : (string) $event;
        Cache::forget(self::cacheKey($id));
        Cache::forget('live.overview.'.auth()->id());
    }

    /**
     * Live stats for every event the user can manage, for the command-center event picker.
     *
     * @return array<int, array<string, mixed>>
     */
    public function overview(User $user): array
    {
        return Cache::remember('live.overview.'.$user->id, self::OVERVIEW_TTL, function () use ($user) {
            $events = app(EventManagementService::class)->eventsQuery($user)
                ->get(['id', 'title', 'status', 'starts_at', 'ends_at', 'organizer_id']);

            return $events->map(fn (Event $event) => [
                'id' => $event->id,
                'title' => $event->title,
                'status' => $event->status,
                'starts_at' => $event->starts_at?->toIso8601String(),
                'ends_at' => $event->ends_at?->toIso8601String(),
                'live' => $this->miniStats($event),
            ])->values()->all();
        });
    }

    /**
     * Full live snapshot for one event: admissions, food board, sales, capacity, alerts.
     *
     * @return array<string, mixed>
     */
    public function snapshot(Event $event): array
    {
        return Cache::remember(self::cacheKey((string) $event->id), self::SNAPSHOT_TTL, function () use ($event) {
            $admission = $this->admissionStats($event);
            $this->dispatchCapacityThresholds($event, $admission);

            return [
                'event' => [
                    'id' => $event->id,
                    'title' => $event->title,
                    'status' => $event->status,
                    'starts_at' => $event->starts_at?->toIso8601String(),
                    'ends_at' => $event->ends_at?->toIso8601String(),
                    'timezone' => $event->timezone ?? null,
                ],
                'generated_at' => now()->toIso8601String(),
                'admission' => $admission,
                'food_board' => $this->foodBoard($event),
                'sales' => $this->salesStats($event),
                'capacity' => $this->capacityInfo($event, $admission),
                'staff' => $this->staffCoverage($event),
                'alerts' => $this->alerts->openAlertsForEvent($event),
            ];
        });
    }

    /**
     * Admission counter: orders scanned in and total guest tickets admitted.
     *
     * @return array<string, mixed>
     */
    private function admissionStats(Event $event): array
    {
        $orders = Order::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at');

        $checkedInOrderIds = (clone $orders)->whereNotNull('checked_in_at')->pluck('id');
        $checkedInOrders = (int) (clone $orders)->whereNotNull('checked_in_at')->count();

        // Guests admitted = ticket quantities on checked-in orders (one scan admits the whole party pass).
        $guestsAdmitted = $checkedInOrderIds->isEmpty()
            ? 0
            : (int) OrderItem::whereIn('order_id', $checkedInOrderIds)
                ->where(fn ($q) => $q->whereNotNull('ticket_tier_id')
                    ->orWhere('line_type', OrderItem::TICKET)
                    ->orWhere('category', 'Tickets'))
                ->sum('quantity');
        if ($guestsAdmitted === 0 && $checkedInOrders > 0) {
            // Orders without explicit ticket lines still admit one guest per scanned order.
            $guestsAdmitted = $checkedInOrders;
        }

        $recent = (clone $orders)->whereNotNull('checked_in_at')
            ->orderByDesc('checked_in_at')->limit(10)
            ->get(['order_number', 'ticket_code', 'customer_name', 'checked_in_at', 'checked_in_by'])
            ->map(fn (Order $o) => [
                'order_number' => $o->order_number,
                'ticket_code' => $o->ticket_code,
                'customer_name' => $o->customer_name,
                'checked_in_at' => $o->checked_in_at?->toIso8601String(),
                'checked_in_by' => $o->checked_in_by,
            ])->all();

        // Scans in the last hour, for a live throughput readout.
        $scansLastHour = (clone $orders)->whereNotNull('checked_in_at')
            ->where('checked_in_at', '>=', now()->subHour())->count();

        return [
            'orders_scanned' => $checkedInOrders,
            'guests_admitted' => $guestsAdmitted,
            'scans_last_hour' => $scansLastHour,
            'recent' => $recent,
        ];
    }

    /**
     * Live food order status board: fulfillment buckets plus per-item prep remaining.
     *
     * @return array<string, mixed>
     */
    private function foodBoard(Event $event): array
    {
        $items = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)
            ->whereNull('orders.deleted_at')
            ->whereIn('orders.status', ['paid', 'confirmed', 'partially_refunded'])
            ->whereNotNull('order_items.menu_item_id')
            ->where('order_items.line_type', '!=', OrderItem::PACKAGE)
            ->toBase()
            ->get([
                'order_items.id',
                'order_items.name',
                'order_items.category',
                'order_items.quantity',
                'order_items.collected_quantity',
                'order_items.handover_status',
                'order_items.preparation_status',
                'order_items.vendor_assignment',
                'order_items.station_handed_over',
                'orders.fulfillment_status',
                'orders.order_number',
            ]);

        $buckets = [];
        $byItem = [];
        foreach ($items as $item) {
            $status = (string) ($item->fulfillment_status ?: 'unprepared');
            $buckets[$status] = ($buckets[$status] ?? 0) + (int) $item->quantity;

            $key = $item->name.'|'.($item->vendor_assignment ?? '');
            $byItem[$key] ??= [
                'name' => $item->name,
                'category' => $item->category,
                'vendor' => $item->vendor_assignment,
                'ordered' => 0,
                'collected' => 0,
            ];
            $byItem[$key]['ordered'] += (int) $item->quantity;
            $byItem[$key]['collected'] += (int) $item->collected_quantity;
        }

        $itemRows = collect($byItem)->map(function (array $row) {
            $row['remaining'] = max(0, $row['ordered'] - $row['collected']);
            $row['fulfillment_rate'] = $row['ordered'] > 0 ? round($row['collected'] / $row['ordered'] * 100, 1) : 0;

            return $row;
        })->sortByDesc('remaining')->take(25)->values()->all();

        $totalPortions = (int) $items->sum('quantity');
        $collectedPortions = (int) $items->sum('collected_quantity');

        return [
            'status_counts' => $buckets,
            'total_portions' => $totalPortions,
            'collected_portions' => $collectedPortions,
            'remaining_portions' => max(0, $totalPortions - $collectedPortions),
            'items' => $itemRows,
        ];
    }

    /**
     * Real-time sales: settled revenue per currency plus order status counts.
     *
     * @return array<string, mixed>
     */
    private function salesStats(Event $event): array
    {
        $orders = Order::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at');

        $byStatus = (clone $orders)
            ->select('status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('status')->pluck('aggregate', 'status');

        // Revenue collected per currency, integer minor units — never mixed across currencies.
        $revenue = (clone $orders)
            ->whereIn('status', ['paid', 'confirmed', 'partially_refunded'])
            ->select('currency', DB::raw('SUM(total_minor) as gross'), DB::raw('SUM(amount_paid_minor) as collected'), DB::raw('COUNT(*) as orders'))
            ->groupBy('currency')->toBase()->get()
            ->map(fn ($row) => [
                'currency' => $row->currency ?: 'USD',
                'gross_minor' => (int) $row->gross,
                'collected_minor' => (int) $row->collected,
                'orders' => (int) $row->orders,
            ])->values()->all();

        $pendingCount = (int) (clone $orders)
            ->whereIn('status', ['payment_submitted', 'under_verification', 'pending_verification', 'awaiting_payment', 'partially_paid'])
            ->count();

        $todayOrders = (clone $orders)->whereDate('created_at', today())->count();

        return [
            'by_status' => $byStatus->map(fn ($c) => (int) $c)->all(),
            'revenue_by_currency' => $revenue,
            'pending_payment_orders' => $pendingCount,
            'orders_today' => $todayOrders,
        ];
    }

    /**
     * Capacity: host operational rule first, then venue area capacities as fallback.
     *
     * @param  array<string, mixed>  $admission
     * @return array<string, mixed>
     */
    private function capacityInfo(Event $event, array $admission): array
    {
        $capacity = HostOperationalRule::where('organizer_id', $event->organizer_id)->value('max_event_capacity');
        $source = 'operational_rule';

        if (! $capacity) {
            $areaCapacity = (int) VenueArea::where('event_id', $event->id)->whereNotNull('capacity')->sum('capacity');
            $capacity = $areaCapacity > 0 ? $areaCapacity : null;
            $source = 'venue_areas';
        }

        $admitted = (int) $admission['guests_admitted'];
        $percent = $capacity ? round($admitted / $capacity * 100, 1) : null;

        return [
            'capacity' => $capacity,
            'source' => $capacity ? $source : 'unlimited',
            'admitted' => $admitted,
            'remaining' => $capacity ? max(0, $capacity - $admitted) : null,
            'percent' => $percent,
            'level' => $percent === null ? 'unknown' : ($percent >= 100 ? 'full' : ($percent >= 95 ? 'critical' : ($percent >= 80 ? 'warning' : 'ok'))),
        ];
    }

    /**
     * Staff coverage: active assignments vs required gate/food stations.
     *
     * @return array<string, mixed>
     */
    private function staffCoverage(Event $event): array
    {
        $assignments = EventWorkerAssignment::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->where('is_active', true)
            ->get(['id', 'user_id', 'worker_role', 'station_assignment', 'status', 'is_active', 'starts_at', 'expires_at', 'invitation_expires_at', 'last_active_at']);

        $active = $assignments->filter(fn (EventWorkerAssignment $a) => $a->isCurrentlyActive());
        $scanners = $active->filter(fn (EventWorkerAssignment $a) => $a->canPerform('scan_qr_tickets') || $a->canPerform('record_event_entry'));
        $collectors = $active->filter(fn (EventWorkerAssignment $a) => $a->canPerform('mark_quantities_collected'));

        $rule = HostOperationalRule::where('organizer_id', $event->organizer_id)->first();
        $stations = is_array($rule?->stations) ? count(array_filter($rule->stations)) : 0;

        return [
            'assigned' => $assignments->count(),
            'active' => $active->count(),
            'active_scanners' => $scanners->count(),
            'active_food_staff' => $collectors->count(),
            'required_stations' => max(1, $stations),
        ];
    }

    /**
     * Compact per-event stats for the overview picker (reuses cached snapshots).
     *
     * @return array<string, mixed>
     */
    private function miniStats(Event $event): array
    {
        $snapshot = $this->snapshot($event);

        return [
            'admitted' => $snapshot['admission']['guests_admitted'],
            'scanned_orders' => $snapshot['admission']['orders_scanned'],
            'remaining_portions' => $snapshot['food_board']['remaining_portions'],
            'capacity_percent' => $snapshot['capacity']['percent'],
            'open_alerts' => count($snapshot['alerts']),
        ];
    }

    /**
     * Fire CapacityThresholdReached once per level per event (guarded by cache flags).
     *
     * @param  array<string, mixed>  $admission
     */
    private function dispatchCapacityThresholds(Event $event, array $admission): void
    {
        $capacity = $this->capacityInfo($event, $admission);
        if (! $capacity['capacity']) {
            return;
        }

        $percent = (float) $capacity['percent'];
        $level = $percent >= 100 ? 'full' : ($percent >= 95 ? 'critical' : ($percent >= 80 ? 'warning' : null));
        if ($level === null) {
            return;
        }

        $flagKey = 'live.capacity.'.$event->id.'.'.$level;
        if (! Cache::add($flagKey, 1, now()->addHours(12))) {
            return; // already announced this level for this event
        }

        event(new CapacityThresholdReached(
            $event,
            (int) $admission['guests_admitted'],
            (int) $capacity['capacity'],
            (int) round($percent),
            $level,
        ));
    }
}
