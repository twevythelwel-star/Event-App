<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreOrderRequest;
use App\Http\Resources\EventResource;
use App\Http\Resources\OrderResource;
use App\Models\Event;
use App\Models\Order;
use App\Payments\PaymentMethods;
use App\Services\CancellationService;
use App\Services\Checkout\ListingStock;
use App\Services\Checkout\TicketTierCatalog;
use App\Services\OrderPlacementService;
use App\Services\Payments\StripeConnectService;
use App\Services\TenantContext;
use App\Support\Currency;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

/**
 * Public event catalog plus the signed-in attendee's ordering flow for the single-page app.
 */
class CatalogController extends Controller
{
    public function __construct(
        protected OrderPlacementService $orderService
    ) {}

    public function events(Request $request): AnonymousResourceCollection
    {
        $search = trim((string) $request->query('search', ''));
        $category = trim((string) $request->query('category', ''));
        $stateCode = strtoupper(trim((string) $request->query('state', '')));
        $city = trim((string) $request->query('city', ''));
        $zipCode = trim((string) $request->query('zip', ''));
        $latitude = $request->query('latitude');
        $longitude = $request->query('longitude');
        $radiusMiles = (float) $request->query('radius_miles', 25);
        $priceMin = $request->query('price_min');
        $priceMax = $request->query('price_max');
        $availableOnly = $request->boolean('available');

        $request->validate([
            'state' => ['nullable', 'string', 'size:2'],
            'city' => ['nullable', 'string', 'max:120'],
            'zip' => ['nullable', 'regex:/^\d{5}(?:-\d{4})?$/'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'radius_miles' => ['nullable', 'numeric', 'min:1', 'max:250'],
            'price_min' => ['nullable', 'numeric', 'min:0'],
            'price_max' => ['nullable', 'numeric', 'min:0', 'gte:price_min'],
            'available' => ['nullable', 'boolean'],
        ]);
        if (($latitude !== null) !== ($longitude !== null)) {
            throw ValidationException::withMessages(['latitude' => 'Latitude and longitude must be supplied together.']);
        }

        $perPage = min(48, max(12, (int) $request->query('per_page', 24)));
        $events = TenantContext::withoutTenantScope(function () use (
            $perPage, $search, $category, $stateCode, $city, $zipCode,
        ) {
            $query = Event::query()
                ->where('status', 'published')
                ->where('visibility', 'public')
                ->where('country_code', 'US')
                ->with(['state', 'mediaItems', 'culturalCategories', 'countries', 'dishes', 'customDishes', 'menuItems' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order')]);

            if ($stateCode !== '') {
                $query->where('state_code', $stateCode);
            }
            if ($city !== '') {
                $query->whereRaw('LOWER(city) = ?', [mb_strtolower($city)]);
            }
            if ($zipCode !== '') {
                $query->where('zip_code', $zipCode);
            }

            if ($search !== '') {
                $like = '%'.strtolower($search).'%';
                $query->where(function ($q) use ($like) {
                    $q->whereRaw('LOWER(title) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(category, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(venue_name, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(venue_address, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(organizer_name, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(description, \'\')) LIKE ?', [$like]);
                });
            }

            if ($category !== '' && strtolower($category) !== 'all' && strtolower($category) !== 'all events') {
                $catLike = '%'.strtolower($category).'%';
                $query->where(function ($q) use ($catLike) {
                    $q->whereRaw('LOWER(COALESCE(category, \'\')) LIKE ?', [$catLike])
                        ->orWhereRaw('LOWER(title) LIKE ?', [$catLike]);
                });
            }

            $page = $query->orderByDesc('is_featured')->orderBy('event_date_iso')->orderBy('start_time')->paginate($perPage)->withQueryString();

            return $page;
        });

        $eventItems = $events->getCollection();

        if ($latitude !== null && $longitude !== null) {
            $eventItems = $eventItems->filter(function (Event $event) use ($latitude, $longitude, $radiusMiles) {
                if ($event->latitude === null || $event->longitude === null) {
                    return false;
                }
                $lat1 = deg2rad((float) $latitude);
                $lat2 = deg2rad((float) $event->latitude);
                $deltaLat = $lat2 - $lat1;
                $deltaLon = deg2rad((float) $event->longitude - (float) $longitude);
                $a = sin($deltaLat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($deltaLon / 2) ** 2;
                $distanceMiles = 3959 * 2 * asin(min(1, sqrt($a)));

                return $distanceMiles <= $radiusMiles;
            })->values();
        }

        if ($availableOnly) {
            $eventItems = $eventItems->filter(fn (Event $event) => $event->isOrderingAllowed());
        }
        // Ticket counts for the whole page in grouped queries, not per event.
        $stock = ListingStock::forEvents($eventItems);
        if ($priceMin !== null || $priceMax !== null) {
            // Compared in integer minor units in each event's own currency; the filter values are parsed exactly.
            $eventItems = $eventItems->filter(function (Event $event) use ($priceMin, $priceMax, $stock) {
                $currency = (string) ($event->currency ?: Currency::defaultCode());
                $prices = collect(TicketTierCatalog::sellable($event, null, $stock[$event->id] ?? null))->pluck('price_minor')
                    ->merge($event->menuItems->where('is_active', true)->map(fn ($item) => $item->price_minor))
                    ->filter(fn ($minor) => $minor !== null && (int) $minor >= 0)
                    ->map(fn ($minor) => (int) $minor);
                $lowest = $prices->isEmpty() ? 0 : $prices->min();

                return ($priceMin === null || $lowest >= Money::parse((string) $priceMin, $currency)->minor())
                    && ($priceMax === null || $lowest <= Money::parse((string) $priceMax, $currency)->minor());
            })->values();
        }

        $events->setCollection($eventItems->map(fn (Event $event) => (new EventResource($event))->withListingStock($stock[$event->id] ?? null)));

        return EventResource::collection($events);
    }

    public function placeOrder(StoreOrderRequest $request, string $eventSlug): JsonResponse
    {
        $event = TenantContext::withoutTenantScope(
            fn () => Event::where('slug', $eventSlug)->where('status', 'published')->where('visibility', '!=', 'private')->first()
        );

        if (! $event) {
            return response()->json(['error' => 'Event not found.'], 404);
        }

        $data = $request->validated();
        $method = (string) ($data['method'] ?? '');
        if ($method !== 'free' && ! in_array($method, array_column(PaymentMethods::availableFor($event), 'value'), true)) {
            return response()->json(['error' => 'That payment method is not available for this event.'], 422);
        }

        $result = TenantContext::withoutTenantScope(
            fn () => $this->orderService->placeOrder($event, $data, $request->user())
        );

        if (! $result['success']) {
            return response()->json(['error' => $result['error']], $result['status_code'] ?? 422);
        }

        $order = $result['order'];
        if (PaymentMethods::isProcessor($method)) {
            try {
                $intent = app(StripeConnectService::class)->createPaymentIntent($order, $method);
            } catch (\Throwable $exception) {
                report($exception);

                return response()->json([
                    'error' => 'The order was created, but payment setup did not complete. Retry with the same checkout key.',
                    'order' => (new OrderResource($order))->resolve($request),
                ], 503);
            }

            return (new OrderResource($order))->additional([
                'payment' => [
                    'provider' => 'stripe',
                    'client_secret' => $intent['client_secret'],
                ],
            ])->response()->setStatusCode(201);
        }

        return (new OrderResource($order))->response()->setStatusCode(201);
    }

    public function myOrders(Request $request): AnonymousResourceCollection
    {
        $orders = TenantContext::withoutTenantScope(fn () => Order::query()
            ->where('user_id', $request->user()->id)
            ->with('items')
            ->latest()
            ->paginate(min(100, max(10, (int) $request->query('per_page', 25))))->withQueryString());

        return OrderResource::collection($orders);
    }

    public function requestCancellation(Request $request, string $orderId, CancellationService $cancellations): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $order = Order::withoutGlobalScopes()->whereKey($orderId)->where('user_id', $request->user()->id)->firstOrFail();
        try {
            $cancellations->request($request->user(), $order, $data['reason'] ?? null);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return (new OrderResource($order->fresh(['items', 'event'])))->response();
    }
}
