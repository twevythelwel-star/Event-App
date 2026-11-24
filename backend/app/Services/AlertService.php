<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\HostOperationalRule;
use App\Models\LiveAlert;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Operational alert engine for the Live Event Command Center. evaluate() computes the
 * current alert set for an event, persists newly triggered alerts to live_alerts and
 * auto-resolves ones that no longer apply — so hosts always see the live picture.
 */
class AlertService
{
    /** Menu items at or below this many portions in stock raise a low-inventory alert. */
    private const LOW_STOCK_THRESHOLD = 10;

    /** Manual-payment orders older than this during an active event window raise a payment alert. */
    private const PAYMENT_STALE_MINUTES = 120;

    /**
     * Evaluate all alert conditions for an event, reconcile live_alerts rows, and
     * return the currently open alerts (persisted + freshly computed).
     *
     * @return array<int, array<string, mixed>>
     */
    public function evaluate(Event $event): array
    {
        $triggered = array_merge(
            $this->capacityAlerts($event),
            $this->inventoryAlerts($event),
            $this->paymentAlerts($event),
            $this->staffCoverageAlerts($event),
        );

        $this->reconcile($event, $triggered);

        return $this->sortBySeverity(
            LiveAlert::withoutGlobalScopes()
                ->where('event_id', $event->id)
                ->whereNull('resolved_at')
                ->orderByDesc('created_at')
                ->limit(50)
                ->get()
        )
            ->map(fn (LiveAlert $a) => [
                'id' => $a->id,
                'type' => $a->type,
                'severity' => $a->severity,
                'message' => $a->message,
                'context' => $a->context,
                'created_at' => $a->created_at?->toIso8601String(),
            ])->all();
    }

    /**
     * Open alerts across every event an organizer/user can see.
     *
     * @return array<int, array<string, mixed>>
     */
    public function openAlertsForEvent(Event $event): array
    {
        return $this->evaluate($event);
    }

    /**
     * Open alerts for all events the user manages (command-center overview badge).
     *
     * @return array<int, array<string, mixed>>
     */
    public function openAlertsForUser(User $user): array
    {
        $organizerIds = app(EventManagementService::class)->manageableOrganizerIds($user);

        return $this->sortBySeverity(
            LiveAlert::withoutGlobalScopes()
                ->whereNull('resolved_at')
                ->when($organizerIds !== null, fn ($q) => $q->whereIn('organizer_id', $organizerIds))
                ->with('event:id,title')
                ->orderByDesc('created_at')
                ->limit(100)
                ->get()
        )
            ->map(fn (LiveAlert $a) => [
                'id' => $a->id,
                'event_id' => $a->event_id,
                'event_title' => $a->event?->title,
                'type' => $a->type,
                'severity' => $a->severity,
                'message' => $a->message,
                'created_at' => $a->created_at?->toIso8601String(),
            ])->all();
    }

    /**
     * Sort alerts critical → warning → info, newest first within a severity.
     *
     * @param  Collection<int, LiveAlert>  $alerts
     * @return Collection<int, LiveAlert>
     */
    private function sortBySeverity($alerts)
    {
        $rank = ['critical' => 0, 'warning' => 1, 'info' => 2];

        return $alerts->sortBy([
            fn (LiveAlert $a, LiveAlert $b) => ($rank[$a->severity] ?? 3) <=> ($rank[$b->severity] ?? 3),
            fn (LiveAlert $a, LiveAlert $b) => $b->created_at <=> $a->created_at,
        ])->values();
    }

    /**
     * @return array<int, array{type: string, severity: string, message: string, context: array<string, mixed>}>
     */
    private function capacityAlerts(Event $event): array
    {
        $capacity = HostOperationalRule::where('organizer_id', $event->organizer_id)->value('max_event_capacity');
        if (! $capacity) {
            return [];
        }

        $admitted = (int) OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)
            ->whereNull('orders.deleted_at')
            ->whereNotNull('orders.checked_in_at')
            ->where(fn ($q) => $q->whereNotNull('order_items.ticket_tier_id')
                ->orWhere('order_items.line_type', OrderItem::TICKET)
                ->orWhere('order_items.category', 'Tickets'))
            ->sum('order_items.quantity');

        // Orders without ticket lines still count one admission each.
        $ticketless = (int) Order::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at')
            ->whereNotNull('checked_in_at')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('order_items')
                ->whereColumn('order_items.order_id', 'orders.id')
                ->where(fn ($w) => $w->whereNotNull('ticket_tier_id')->orWhere('line_type', OrderItem::TICKET)->orWhere('category', 'Tickets')))
            ->count();
        $admitted += $ticketless;

        $percent = $capacity > 0 ? round($admitted / $capacity * 100, 1) : 0;
        $alerts = [];

        if ($percent >= 100) {
            $alerts[] = $this->alert('capacity_full', 'critical',
                "Event is at capacity: {$admitted}/{$capacity} guests admitted.",
                ['admitted' => $admitted, 'capacity' => $capacity, 'percent' => $percent]);
        } elseif ($percent >= 95) {
            $alerts[] = $this->alert('capacity_critical', 'critical',
                "Capacity critical: {$admitted}/{$capacity} guests admitted ({$percent}%).",
                ['admitted' => $admitted, 'capacity' => $capacity, 'percent' => $percent]);
        } elseif ($percent >= 80) {
            $alerts[] = $this->alert('capacity_warning', 'warning',
                "Capacity warning: {$admitted}/{$capacity} guests admitted ({$percent}%).",
                ['admitted' => $admitted, 'capacity' => $capacity, 'percent' => $percent]);
        }

        return $alerts;
    }

    /**
     * @return array<int, array{type: string, severity: string, message: string, context: array<string, mixed>}>
     */
    private function inventoryAlerts(Event $event): array
    {
        $lowStock = MenuItem::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->where('is_active', true)
            ->whereNotNull('available_stock')
            ->where('available_stock', '<=', self::LOW_STOCK_THRESHOLD)
            ->orderBy('available_stock')
            ->limit(10)
            ->get(['id', 'name', 'available_stock']);

        if ($lowStock->isEmpty()) {
            return [];
        }

        return [[
            'type' => 'low_inventory',
            'severity' => $lowStock->contains(fn ($m) => (int) $m->available_stock <= 0) ? 'critical' : 'warning',
            'message' => 'Low menu stock: '.$lowStock->map(fn ($m) => "{$m->name} ({$m->available_stock})")->implode(', '),
            'context' => ['items' => $lowStock->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'stock' => (int) $m->available_stock])->all()],
        ]];
    }

    /**
     * @return array<int, array{type: string, severity: string, message: string, context: array<string, mixed>}>
     */
    private function paymentAlerts(Event $event): array
    {
        $alerts = [];

        $stale = (int) Order::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at')
            ->whereIn('status', ['payment_submitted', 'under_verification'])
            ->where('created_at', '<=', now()->subMinutes(self::PAYMENT_STALE_MINUTES))
            ->count();
        if ($stale > 0) {
            $alerts[] = $this->alert('payment_review_stale', 'warning',
                "{$stale} payment(s) awaiting verification for over ".self::PAYMENT_STALE_MINUTES.' minutes.',
                ['orders' => $stale]);
        }

        $recentlyRejected = (int) Order::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at')
            ->where('status', 'rejected')
            ->where('updated_at', '>=', now()->subHours(2))
            ->count();
        if ($recentlyRejected > 0) {
            $alerts[] = $this->alert('payments_rejected', 'warning',
                "{$recentlyRejected} payment(s) rejected in the last 2 hours — attendees may need support.",
                ['orders' => $recentlyRejected]);
        }

        return $alerts;
    }

    /**
     * @return array<int, array{type: string, severity: string, message: string, context: array<string, mixed>}>
     */
    private function staffCoverageAlerts(Event $event): array
    {
        // Only relevant while the event is live or about to start.
        $windowStart = $event->starts_at?->copy()->subHour() ?? now()->subHour();
        $windowEnd = $event->ends_at ?? now()->addHours(6);
        if (now()->lt($windowStart) || now()->gt($windowEnd)) {
            return [];
        }

        $activeScanners = EventWorkerAssignment::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->where('is_active', true)
            ->get()
            ->filter(fn (EventWorkerAssignment $a) => $a->isCurrentlyActive()
                && ($a->canPerform('scan_qr_tickets') || $a->canPerform('record_event_entry')));

        $activeCollectors = EventWorkerAssignment::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->where('is_active', true)
            ->get()
            ->filter(fn (EventWorkerAssignment $a) => $a->isCurrentlyActive() && $a->canPerform('mark_quantities_collected'));

        $alerts = [];
        if ($activeScanners->isEmpty()) {
            $alerts[] = $this->alert('staff_no_scanners', 'critical',
                'No active ticket scanners assigned during the event window.',
                ['active_scanners' => 0]);
        } elseif ($activeScanners->count() < 2) {
            $alerts[] = $this->alert('staff_thin_gate_coverage', 'warning',
                "Only {$activeScanners->count()} active scanner(s) on duty — consider adding coverage.",
                ['active_scanners' => $activeScanners->count()]);
        }

        $remainingFood = (int) OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)
            ->whereNull('orders.deleted_at')
            ->whereIn('orders.status', ['paid', 'confirmed', 'partially_refunded'])
            ->whereNotNull('order_items.menu_item_id')
            ->where('order_items.line_type', '!=', OrderItem::PACKAGE)
            ->whereColumn('order_items.collected_quantity', '<', 'order_items.quantity')
            ->count();

        if ($remainingFood > 0 && $activeCollectors->isEmpty()) {
            $alerts[] = $this->alert('staff_no_food_staff', 'critical',
                "{$remainingFood} food item line(s) awaiting handover but no active food staff assigned.",
                ['uncollected_lines' => $remainingFood]);
        }

        return $alerts;
    }

    /**
     * @param  array<int, array{type: string, severity: string, message: string, context: array<string, mixed>}>  $triggered
     */
    private function reconcile(Event $event, array $triggered): void
    {
        $existing = LiveAlert::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->whereNull('resolved_at')
            ->get()
            ->keyBy('type');

        $seen = [];
        foreach ($triggered as $alert) {
            $type = $alert['type'];
            $seen[] = $type;

            $row = $existing->get($type);
            if (! $row) {
                LiveAlert::create([
                    'organizer_id' => $event->organizer_id,
                    'event_id' => $event->id,
                    'type' => $type,
                    'severity' => $alert['severity'],
                    'message' => $alert['message'],
                    'context' => $alert['context'],
                ]);
            } else {
                // Keep the message/context fresh while the condition persists; escalate severity if needed.
                $severityRank = ['info' => 0, 'warning' => 1, 'critical' => 2];
                $row->fill([
                    'message' => $alert['message'],
                    'context' => $alert['context'],
                    'severity' => ($severityRank[$alert['severity']] ?? 0) > ($severityRank[$row->severity] ?? 0)
                        ? $alert['severity']
                        : $row->severity,
                ])->save();
            }
        }

        // Resolve open alerts whose condition no longer triggers.
        LiveAlert::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->whereNull('resolved_at')
            ->when($seen !== [], fn ($q) => $q->whereNotIn('type', $seen))
            ->update(['resolved_at' => now()]);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{type: string, severity: string, message: string, context: array<string, mixed>}
     */
    private function alert(string $type, string $severity, string $message, array $context = []): array
    {
        return ['type' => $type, 'severity' => $severity, 'message' => $message, 'context' => $context];
    }
}
