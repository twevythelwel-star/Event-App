<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\CancellationRequest;
use App\Models\CashPayment;
use App\Models\Event;
use App\Models\EventPassProduct;
use App\Models\EventSeries;
use App\Models\NotificationLog;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\PassPurchase;
use App\Models\RefundRequest;
use App\Models\Settlement;
use App\Models\User;
use App\Services\Tenancy\TenantBoundary;
use App\Services\TenantContext;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a management route inside one organizer. The organizer is taken from the record the route names; anyone
 * outside it gets a 404, so the record's existence is not confirmed. For the rest of the request the organizer is
 * the active tenant, so every tenant-scoped query is limited to it.
 *
 * Usage:
 *   ->middleware('tenant')         routes naming an event: {event}, {id}, {eventId} or {eventSlug}
 *   ->middleware('tenant:order')   routes naming an order: {orderId} or {order}
 *   ->middleware('tenant:record')  routes naming another organizer-owned record (see RECORD_PARAMETERS)
 *
 * A record that belongs to an event (directly or through its order) is checked against that event, so the event's
 * active staff keep their access; any other record needs organizer access.
 */
class EnsureTenantAccess
{
    private const EVENT_PARAMETERS = ['event', 'id', 'eventId'];

    private const ORDER_PARAMETERS = ['orderId', 'order'];

    /**
     * Route parameter => the organizer-owned model it names.
     *
     * @var array<string, class-string<Model>>
     */
    public const RECORD_PARAMETERS = [
        'cancellationId' => CancellationRequest::class,
        'refundRequest' => RefundRequest::class,
        'receiptId' => CashPayment::class,
        'logId' => NotificationLog::class,
        'settlementId' => Settlement::class,
        'series' => EventSeries::class,
        'product' => EventPassProduct::class,
        'purchase' => PassPurchase::class,
    ];

    public function __construct(private readonly TenantBoundary $boundary) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $resource = 'event'): Response
    {
        $user = $request->user();
        $organizerId = $user instanceof User ? $this->allowedOrganizer($request, $user, $resource) : null;
        $organizer = $organizerId !== null ? Organizer::find($organizerId) : null;

        if ($organizer === null) {
            abort(404);
        }

        TenantContext::set($organizer);

        try {
            return $next($request);
        } finally {
            TenantContext::clear();
        }
    }

    /** The organizer of the route's record when $user may act inside it, otherwise null. */
    private function allowedOrganizer(Request $request, User $user, string $resource): ?string
    {
        if ($resource === 'record') {
            $record = $this->routeRecord($request);
            if ($record === null) {
                return null;
            }
            $event = $this->eventOf($record);
            $organizerId = (string) $record->getAttribute('organizer_id');

            // A record must belong to the same organizer as its event; a mismatch is never trusted.
            if ($event !== null && (string) $event->organizer_id !== $organizerId) {
                return null;
            }

            $allowed = $event !== null
                ? $this->boundary->allowsEvent($user, $event)
                : $this->boundary->allowsOrganizer($user, $organizerId);

            return $allowed ? $organizerId : null;
        }

        $event = $resource === 'order' ? $this->orderEvent($request) : $this->routeEvent($request);

        return $event !== null && $this->boundary->allowsEvent($user, $event) ? (string) $event->organizer_id : null;
    }

    private function routeEvent(Request $request): ?Event
    {
        $slug = $request->route('eventSlug');
        if (is_string($slug) && $slug !== '') {
            return Event::allTenants()->where('slug', $slug)->first();
        }

        $event = $this->namedRecord($request, self::EVENT_PARAMETERS, Event::class);

        return $event instanceof Event ? $event : null;
    }

    private function orderEvent(Request $request): ?Event
    {
        $order = $this->namedRecord($request, self::ORDER_PARAMETERS, Order::class);

        return $order instanceof Order ? $this->event($order->event_id) : null;
    }

    private function routeRecord(Request $request): ?Model
    {
        foreach (self::RECORD_PARAMETERS as $parameter => $model) {
            if ($request->route($parameter) !== null) {
                return $this->namedRecord($request, [$parameter], $model);
            }
        }

        return null;
    }

    /**
     * The event a record belongs to: its own event_id, or its order's event. Not every record has either column, so
     * they are read from the raw attributes (a missing column is no event, not an error).
     */
    private function eventOf(Model $record): ?Event
    {
        $attributes = $record->getAttributes();
        $eventId = $attributes['event_id'] ?? null;
        if ($eventId === null && ($attributes['order_id'] ?? null) !== null) {
            $eventId = Order::withoutGlobalScopes()->whereKey($attributes['order_id'])->value('event_id');
        }

        return $eventId !== null ? $this->event($eventId) : null;
    }

    private function event(mixed $eventId): ?Event
    {
        return Event::allTenants()->whereKey($eventId)->first();
    }

    /**
     * The first named route parameter as a $model, loaded across tenants (the boundary check comes next). Route model
     * binding may already have loaded it.
     *
     * @param  list<string>  $parameters
     * @param  class-string<Model>  $model
     */
    private function namedRecord(Request $request, array $parameters, string $model): ?Model
    {
        foreach ($parameters as $parameter) {
            $value = $request->route($parameter);
            if ($value instanceof $model) {
                return $value;
            }
            if (is_scalar($value) && (string) $value !== '') {
                return $model::query()->withoutGlobalScopes()->whereKey((string) $value)->first();
            }
        }

        return null;
    }
}
