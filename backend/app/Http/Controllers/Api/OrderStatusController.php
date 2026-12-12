<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ModifyOrderRequest;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\OrderModificationService;
use App\Services\OrderOperationsService;
use App\Services\OrderPlacementException;
use App\Services\OrderPlacementService;
use App\Support\PaymentStatusPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Customer-facing order status for the food-commerce flow.
 *
 * GET  /api/v1/orders/{order}/status  — poll for payment + fulfillment state, pickup details and
 *                                       the append-only status history (the polling fallback for
 *                                       real-time updates; OrderStatusUpdated drives notifications).
 * PATCH /api/v1/orders/{order}        — modify food lines, pickup window and dietary flags before
 *                                       the host's modification cutoff.
 */
class OrderStatusController extends Controller
{
    /** Customer-facing names for the kitchen statuses (placed → confirmed → preparing → ready → picked up). */
    public const FULFILLMENT_LABELS = [
        'unprepared' => 'Placed',
        'accepted' => 'Confirmed',
        'preparing' => 'Preparing',
        'ready_for_pickup' => 'Ready for pickup',
        'collected' => 'Picked up',
    ];

    private const FULL_VIEW = 'full';

    private const STAFF_VIEW = 'staff';

    public function __construct(
        private readonly OrderPlacementService $orders,
        private readonly OrderOperationsService $operations,
        private readonly OrderModificationService $modifications,
    ) {}

    public function show(Request $request, string $order): JsonResponse
    {
        $orderModel = $this->findOrder($order);
        $view = $orderModel ? $this->viewFor($request, $orderModel) : null;
        if (! $orderModel || $view === null) {
            return response()->json(['error' => 'Order not found.'], 404);
        }

        return response()->json(['data' => $this->presentFor($orderModel, $view)]);
    }

    public function stream(Request $request, string $order): StreamedResponse|JsonResponse
    {
        $orderModel = $this->findOrder($order);
        $view = $orderModel ? $this->viewFor($request, $orderModel) : null;
        if (! $orderModel || $view === null) {
            return response()->json(['error' => 'Order not found.'], 404);
        }

        $payload = json_encode($this->presentFor($orderModel, $view), JSON_UNESCAPED_SLASHES);

        return response()->stream(function () use ($payload): void {
            echo "retry: 5000\n";
            echo "event: order.status\n";
            echo "data: {$payload}\n\n";
            if (ob_get_level() > 0) {
                @ob_flush();
            }
            flush();
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function modify(ModifyOrderRequest $request, string $order): JsonResponse
    {
        // ModifyOrderRequest answers 404 unless this is the customer's own order (or a system admin's view).
        $orderModel = $request->order();
        $user = $request->user();

        $data = $request->validated();

        try {
            $updated = $this->modifications->modify($user, $orderModel, $data);
        } catch (OrderPlacementException|\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->present($updated->loadMissing(['items', 'statusHistory', 'pickupWindow', 'event']))]);
    }

    private function findOrder(string $id): ?Order
    {
        return Order::withoutGlobalScopes()
            ->where('id', $id)
            ->orWhere('order_number', strtoupper(trim($id)))
            ->orWhere('ticket_code', strtoupper(trim($id)))
            ->with(['items', 'statusHistory', 'pickupWindow', 'event'])
            ->first();
    }

    /**
     * Which payload this viewer gets: the full one for the buyer and for staff who verify payments or take cash; the
     * staff one, without money or payment state, for those who only scan tickets or collect food; none otherwise.
     */
    private function viewFor(Request $request, Order $order): ?string
    {
        $user = $request->user();
        if ($this->orders->isUserAuthorizedForOrder($order, $user)) {
            return self::FULL_VIEW;
        }
        $caps = $this->operations->capabilities($user, $order);
        if ($caps['verify'] || $caps['cash']) {
            return self::FULL_VIEW;
        }

        return $caps['collect'] || $caps['scan'] ? self::STAFF_VIEW : null;
    }

    /**
     * The payload for staff who only scan or collect: the order without prices, totals, payment state, the history
     * notes and modification reasons that name it, and with the handover yes/no the worker terminal shows instead.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withoutPaymentDetails(array $payload, Order $order): array
    {
        unset($payload['status'], $payload['status_label'], $payload['totals'], $payload['modification']);
        $payload['cleared_for_handover'] = $order->isEligibleForHandover();
        $payload['items'] = $payload['items']->map(fn (array $item) => array_diff_key($item, array_flip(['unit_minor', 'line_total_minor', 'currency'])));
        $payload['history'] = $payload['history']->map(fn (array $entry) => array_diff_key($entry, array_flip(['status', 'note'])));

        return $payload;
    }

    /** @return array<string, mixed> */
    private function presentFor(Order $order, string $view): array
    {
        $payload = $this->present($order->loadMissing(['items', 'statusHistory', 'pickupWindow', 'event']));

        return $view === self::STAFF_VIEW ? $this->withoutPaymentDetails($payload, $order) : $payload;
    }

    /** The polling payload: current state, fulfillment detail, pickup info and history. */
    private function present(Order $order): array
    {
        $window = $order->pickupWindow;
        $event = $order->event;

        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'ticket_code' => $order->ticket_code,
            'status' => $order->status,
            'fulfillment_status' => $order->fulfillment_status,
            'status_label' => PaymentStatusPresenter::label($order->status),
            'fulfillment_label' => self::FULFILLMENT_LABELS[$order->fulfillment_status] ?? ucwords(str_replace('_', ' ', (string) $order->fulfillment_status)),
            'food_fulfillment_method' => $order->food_fulfillment_method,
            'pickup_window' => $order->pickup_window ? [
                'key' => $order->pickup_window,
                'id' => $window?->id,
                'label' => $window?->label() ?? $order->pickup_window,
                'start' => $window?->start_time,
                'end' => $window?->end_time,
            ] : null,
            'delivery_location' => $order->delivery_location,
            'dietary_requirements' => $order->dietary_requirements ?? [],
            'pickup_instructions' => $event?->pickup_instructions,
            'all_handed_over' => (bool) $order->all_handed_over,
            'items' => $order->items->map(fn (OrderItem $item) => [
                'id' => $item->id,
                'name' => $item->name,
                'category' => $item->category,
                'quantity' => (int) $item->quantity,
                'collected_quantity' => (int) $item->collected_quantity,
                'unit_minor' => (int) $item->unit_price_minor,
                'line_total_minor' => (int) $item->unit_price_minor * (int) $item->quantity,
                'currency' => $item->currency ?: $order->currency,
                'preparation_status' => $item->preparation_status,
                'estimated_prep_minutes' => $item->prep_minutes,
                'handover_status' => $item->handover_status,
                'options' => $item->selected_options_summary ?? [],
                'customizations' => $item->customizations ?? [],
                'special_instructions' => $item->special_instructions,
                'line_type' => $item->line_type,
            ])->values(),
            'totals' => [
                'currency' => $order->currency,
                'subtotal_minor' => (int) $order->subtotal_minor,
                'discount_minor' => (int) $order->discount_minor,
                'fees_minor' => (int) $order->fees_minor,
                'tax_minor' => (int) $order->tax_minor,
                'total_minor' => (int) $order->total_minor,
                'amount_paid_minor' => (int) $order->amount_paid_minor,
            ],
            'history' => $order->statusHistory->map(fn ($h) => [
                'status' => $h->status,
                'fulfillment_status' => $h->fulfillment_status,
                'note' => $h->note,
                'at' => $h->created_at?->toIso8601String(),
            ])->values(),
            'modification' => $this->modifications->modificationInfo($order),
            'modified_at' => $order->modifications->first()?->created_at?->toIso8601String(),
            'server_time' => Carbon::now()->toIso8601String(),
        ];
    }
}
