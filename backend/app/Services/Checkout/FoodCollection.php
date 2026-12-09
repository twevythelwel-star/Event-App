<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\Models\Event;
use App\Models\Order;
use App\Services\Events\EventSchedule;
use App\Services\OrderPlacementException;
use App\Services\PickupWindowService;

/**
 * How the customer collects their food: pickup (in a pickup window when the host set them, each with its own
 * order limit) or, where the host offers it, delivery to a table or area.
 */
final class FoodCollection
{
    /**
     * How the customer collects their food: pickup (in a pickup window when the host set them, each with its own
     * order limit) or, where the host offers it, delivery to a table or area. The event row is locked, so the
     * window counts cannot race.
     *
     * @param  array<string, mixed>  $choice  request input: method, pickup_window, delivery_location
     * @return array{food_fulfillment_method: string, pickup_window: ?string, pickup_window_id: ?string, delivery_location: ?string}
     */
    public function choose(Event $event, array $choice): array
    {
        if ($event->food_max_orders) {
            $foodOrders = Order::withoutGlobalScopes()->where('event_id', $event->id)->whereNotIn('status', ['cancelled', 'refunded'])
                ->whereHas('items', fn ($q) => $q->whereNotNull('menu_item_id'))->count();
            if ($foodOrders >= $event->food_max_orders) {
                throw new OrderPlacementException('Food orders for this event are full.');
            }
        }

        $method = ($choice['method'] ?? 'pickup') === 'delivery' ? 'delivery' : 'pickup';
        if ($method === 'delivery') {
            if ($event->food_fulfillment !== 'pickup_and_delivery') {
                throw new OrderPlacementException('This event offers food pickup only.');
            }
            $where = trim((string) ($choice['delivery_location'] ?? ''));
            if (mb_strlen($where) < 2) {
                throw new OrderPlacementException('Tell us your table number or area for food delivery.');
            }

            return ['food_fulfillment_method' => 'delivery', 'pickup_window' => null, 'pickup_window_id' => null, 'delivery_location' => mb_substr($where, 0, 160)];
        }

        $windows = [];
        foreach ($event->pickupWindows() as $w) {
            $windows[EventSchedule::windowKey($w)] = $w;
        }
        if ($windows === []) {
            return ['food_fulfillment_method' => 'pickup', 'pickup_window' => null, 'pickup_window_id' => null, 'delivery_location' => null];
        }
        $key = (string) ($choice['pickup_window'] ?? '');
        $window = $windows[$key] ?? null;
        if (! $window) {
            throw new OrderPlacementException('Choose a pickup time for your food.');
        }
        if (! empty($window['max_orders'])) {
            $taken = Order::withoutGlobalScopes()->where('event_id', $event->id)->where('pickup_window', $key)
                ->whereNotIn('status', ['cancelled', 'refunded'])->count();
            if ($taken >= (int) $window['max_orders']) {
                throw new OrderPlacementException("The {$window['start']}–{$window['end']} pickup time is full. Choose another.");
            }
        }

        // Link the slot row so capacity and reporting can count by id as well as by key.
        $slot = app(PickupWindowService::class)->windowFor($event, $key);

        return ['food_fulfillment_method' => 'pickup', 'pickup_window' => $key, 'pickup_window_id' => $slot?->id, 'delivery_location' => null];
    }
}
