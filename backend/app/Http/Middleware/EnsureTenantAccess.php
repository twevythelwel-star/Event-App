<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Event;
use App\Models\Order;
use App\Services\Tenancy\TenantBoundary;
use App\Services\TenantContext;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a management route inside one organizer. The organizer is taken from the event (or order) the route names;
 * anyone outside it gets a 404, so the record's existence is not confirmed. For the rest of the request the
 * organizer is the active tenant, so every tenant-scoped query is limited to it.
 *
 * Usage: ->middleware('tenant') for routes naming an event ({event}, {id} or {eventId}),
 * ->middleware('tenant:order') for routes naming an order ({orderId} or {order}).
 */
class EnsureTenantAccess
{
    private const EVENT_PARAMETERS = ['event', 'id', 'eventId'];

    private const ORDER_PARAMETERS = ['orderId', 'order'];

    public function __construct(private readonly TenantBoundary $boundary) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $resource = 'event'): Response
    {
        $user = $request->user();
        $event = $this->resolveEvent($request, $resource);

        if ($user === null || $event === null || ! $this->boundary->allowsEvent($user, $event)) {
            abort(404);
        }

        TenantContext::set($event->organizer);

        try {
            return $next($request);
        } finally {
            TenantContext::clear();
        }
    }

    private function resolveEvent(Request $request, string $resource): ?Event
    {
        if ($resource === 'order') {
            $order = $this->routeRecord($request, self::ORDER_PARAMETERS, Order::class);

            return $order instanceof Order
                ? Event::allTenants()->whereKey($order->event_id)->first()
                : null;
        }

        $event = $this->routeRecord($request, self::EVENT_PARAMETERS, Event::class);

        return $event instanceof Event ? $event : null;
    }

    /**
     * The first named route parameter, loaded across tenants (the boundary check comes next).
     *
     * @param  list<string>  $parameters
     * @param  class-string<Event|Order>  $model
     */
    private function routeRecord(Request $request, array $parameters, string $model): ?Model
    {
        foreach ($parameters as $parameter) {
            $value = $request->route($parameter);
            if ($value instanceof $model) {
                return $value;
            }
            if (is_string($value) && $value !== '') {
                return $model::allTenants()->whereKey($value)->first();
            }
        }

        return null;
    }
}
