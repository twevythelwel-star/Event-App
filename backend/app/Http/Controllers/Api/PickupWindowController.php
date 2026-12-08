<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\PickupWindowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pickup slot availability for an event's food orders. Signed-in customers use it to pick a slot;
 * hosts use the same data for planning. Capacity counts only live orders (cancelled/refunded free
 * their slot again).
 */
class PickupWindowController extends Controller
{
    public function __construct(private readonly PickupWindowService $windows) {}

    public function index(Request $request, string $event): JsonResponse
    {
        $eventModel = Event::withoutGlobalScopes()
            ->where('id', $event)
            ->orWhere('slug', $event)
            ->first();

        if (! $eventModel || $eventModel->status !== 'published') {
            return response()->json(['error' => 'Event not found.'], 404);
        }
        if ($eventModel->supports_food_ordering === false || $eventModel->pickupWindows() === []) {
            return response()->json(['data' => []]);
        }

        $rows = $this->windows->forEvent($eventModel)->map(fn ($window) => [
            'id' => $window->id,
            'key' => $window->key,
            'start' => $window->start_time,
            'end' => $window->end_time,
            'label' => $window->label(),
            'max_orders' => $window->max_orders,
            'orders_placed' => $window->ordersPlaced(),
            'remaining' => $window->remainingCapacity(),
            'available' => $window->hasCapacity(),
        ])->values();

        return response()->json(['data' => $rows]);
    }
}
