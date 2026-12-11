<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrganizerApi\ApiAttendeeResource;
use App\Http\Resources\OrganizerApi\ApiEventResource;
use App\Http\Resources\OrganizerApi\ApiOrderResource;
use App\Models\Event;
use App\Models\Order;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;

/**
 * Organizer REST API v1 (read-only). The API key decides the organizer; every query is scoped to it, and anything
 * belonging to another organizer answers 404, the same as something that does not exist.
 */
class OrganizerApiController extends Controller
{
    private const PER_PAGE_MAX = 100;

    public function events(Request $request): AnonymousResourceCollection
    {
        $events = Event::withoutGlobalScopes()->where('organizer_id', $this->organizerId($request))
            ->when($request->query('status'), fn (Builder $q, $status) => $q->where('status', (string) $status))
            ->orderByDesc('starts_at')
            ->paginate($this->perPage($request));

        return ApiEventResource::collection($events);
    }

    public function event(Request $request, string $event): ApiEventResource
    {
        return new ApiEventResource($this->findEvent($request, $event));
    }

    public function orders(Request $request, string $event): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'updated_since' => ['nullable', 'date'],
        ]);
        $model = $this->findEvent($request, $event);
        $orders = Order::withoutGlobalScopes()->whereNull('deleted_at')
            ->where('organizer_id', $model->organizer_id)->where('event_id', $model->id)
            ->when($request->query('status'), fn (Builder $q, $status) => $q->where('status', (string) $status))
            ->when($filters['updated_since'] ?? null, fn (Builder $q, string $since) => $q->where('updated_at', '>=', Carbon::parse($since)))
            ->with('items')
            ->orderBy('created_at')
            ->paginate($this->perPage($request));

        return ApiOrderResource::collection($orders);
    }

    public function order(Request $request, string $order): ApiOrderResource
    {
        $model = Order::withoutGlobalScopes()->whereNull('deleted_at')
            ->where('organizer_id', $this->organizerId($request))->with('items')->findOrFail($order);

        return new ApiOrderResource($model);
    }

    public function attendees(Request $request, string $event): AnonymousResourceCollection
    {
        $model = $this->findEvent($request, $event);
        $tickets = Ticket::withoutGlobalScopes()
            ->whereIn('order_id', Order::withoutGlobalScopes()->select('id')->whereNull('deleted_at')
                ->where('organizer_id', $model->organizer_id)->where('event_id', $model->id))
            ->with(['order' => fn ($q) => $q->withoutGlobalScopes(), 'holder:id,name,email'])
            ->orderBy('order_id')->orderBy('serial')
            ->paginate($this->perPage($request));

        return ApiAttendeeResource::collection($tickets);
    }

    private function organizerId(Request $request): string
    {
        return (string) $request->attributes->get('api_organizer_id');
    }

    private function findEvent(Request $request, string $eventId): Event
    {
        return Event::withoutGlobalScopes()->where('organizer_id', $this->organizerId($request))->findOrFail($eventId);
    }

    private function perPage(Request $request): int
    {
        return max(1, min(self::PER_PAGE_MAX, (int) $request->query('per_page', 50)));
    }
}
