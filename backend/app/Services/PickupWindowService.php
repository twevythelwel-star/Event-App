<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Event;
use App\Models\Order;
use App\Models\PickupWindow;
use App\Services\Events\EventSchedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Pickup slots for an event's food orders.
 *
 * The host configures windows as JSON on the event (events.food_pickup_windows, already validated
 * against the food service hours by EventSchedule). This service mirrors them into the pickup_windows
 * table so orders can reference a slot by id and capacity is counted in one place. Mirroring is
 * idempotent: windows are matched by their "HH:MM-HH:MM" key, updated when the host edits them, and
 * deactivated (never deleted, so past orders keep their link) when the host removes them.
 */
class PickupWindowService
{
    /**
     * Mirror the event's configured windows into pickup_windows and return the active ones in order.
     *
     * @return Collection<int, PickupWindow>
     */
    public function syncForEvent(Event $event): Collection
    {
        $configured = collect($event->pickupWindows())
            ->map(fn (array $w, int $i) => [
                'key' => EventSchedule::windowKey($w),
                'start_time' => $w['start'],
                'end_time' => $w['end'],
                'max_orders' => $w['max_orders'] ?? null,
                'sort_order' => $i,
            ])
            ->values();

        $existing = PickupWindow::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->get()
            ->keyBy('key');

        foreach ($configured as $window) {
            $row = $existing->get($window['key']);
            if ($row) {
                $row->fill([
                    'start_time' => $window['start_time'],
                    'end_time' => $window['end_time'],
                    'max_orders' => $window['max_orders'],
                    'sort_order' => $window['sort_order'],
                    'is_active' => true,
                ])->save();
            } else {
                PickupWindow::withoutGlobalScopes()->create($window + [
                    'organizer_id' => $event->organizer_id,
                    'event_id' => $event->id,
                    'is_active' => true,
                ]);
            }
        }

        // Slots the host removed stay as inactive rows so historical orders keep their reference.
        $staleKeys = $existing->keys()->diff($configured->pluck('key'));
        if ($staleKeys->isNotEmpty()) {
            PickupWindow::withoutGlobalScopes()
                ->where('event_id', $event->id)
                ->whereIn('key', $staleKeys->all())
                ->where('is_active', true)
                ->update(['is_active' => false]);
        }

        return $this->forEvent($event, sync: false);
    }

    /**
     * The event's bookable pickup windows, synced from the host's configuration first.
     *
     * @return Collection<int, PickupWindow>
     */
    public function forEvent(Event $event, bool $sync = true): Collection
    {
        if ($sync) {
            $this->syncForEvent($event);
        }

        return PickupWindow::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('start_time')
            ->get();
    }

    /**
     * The window for a "HH:MM-HH:MM" key, materializing it if checkout hasn't synced yet.
     */
    public function windowFor(Event $event, string $key): ?PickupWindow
    {
        $window = PickupWindow::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->where('key', $key)
            ->first();

        if ($window?->is_active) {
            return $window;
        }

        // Config may have changed since the last sync; refresh once, then re-check.
        $this->syncForEvent($event);

        return PickupWindow::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->where('key', $key)
            ->where('is_active', true)
            ->first();
    }

    /**
     * The instant a pickup window opens on the event's first day, in the event's time zone.
     * Windows are validated to sit inside food service hours, so they never cross midnight relative
     * to service; an end before the start still means the slot runs past midnight.
     */
    public function windowStartAt(PickupWindow $window, Event $event): ?Carbon
    {
        $date = substr((string) ($event->event_date_iso ?: ''), 0, 10);
        if ($date === '') {
            return null;
        }
        try {
            return Carbon::createFromFormat('Y-m-d H:i', "{$date} {$window->start_time}", $event->timezone ?: config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Orders already placed in this window, excluding a given order (used when an order moves slots).
     */
    public function ordersPlaced(PickupWindow $window, ?string $excludeOrderId = null): int
    {
        return Order::withoutGlobalScopes()
            ->where('event_id', $window->event_id)
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->when($excludeOrderId, fn ($q) => $q->where('id', '!=', $excludeOrderId))
            ->where(function ($q) use ($window) {
                $q->where('pickup_window_id', $window->id)->orWhere('pickup_window', $window->key);
            })
            ->count();
    }
}
