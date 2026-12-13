<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Event;
use App\Models\Order;
use App\Services\Events\EventPurchaseEligibility;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureEventOpenForPurchases
{
    /**
     * Refuse a purchase request for an event that is cancelled or over, before the controller runs (decision 0014).
     *
     * The event comes from the route: {event} (bound model or id), {eventSlug} (id or slug), or {order} (the
     * order's event). When none resolves the request passes on, so the controller's own 404 still applies. The
     * services behind these routes check again, so removing this middleware never reopens a closed event.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $event = $this->eventFor($request);
        if ($event !== null && EventPurchaseEligibility::isClosed($event)) {
            $message = EventPurchaseEligibility::messageFor($event);
            if ($request->expectsJson()) {
                return response()->json(['error' => $message, 'code' => 'event_closed'], 409);
            }

            return redirect()->route('events.show', $event->id)->with('error', $message);
        }

        return $next($request);
    }

    private function eventFor(Request $request): ?Event
    {
        $event = $request->route('event');
        if ($event instanceof Event) {
            return $event;
        }
        $key = is_string($event) ? $event : $request->route('eventSlug');
        if (is_string($key) && $key !== '') {
            return Event::allTenants()->where(fn ($query) => $query->where('id', $key)->orWhere('slug', $key))->first();
        }

        $order = $request->route('order');
        if (is_string($order) && $order !== '') {
            $order = Order::withoutGlobalScopes()->find($order);
        }

        return $order instanceof Order ? Event::allTenants()->find($order->event_id) : null;
    }
}
