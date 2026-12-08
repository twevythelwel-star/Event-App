<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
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

    public function __construct(
        private readonly OrderPlacementService $orders,
        private readonly OrderOperationsService $operations,
        private readonly OrderModificationService $modifications,
    ) {}

    public function show(Request $request, string $order): JsonResponse
    {
        $orderModel = $this->findOrder($order);
        if (! $orderModel || ! $this->canView($request, $orderModel)) {
            return response()->json(['error' => 'Order not found.'], 404);
        }

        return response()->json(['data' => $this->present($orderModel->loadMissing(['items', 'statusHistory', 'pickupWindow', 'event']))]);
    }

    public function stream(Request $request, string $order): StreamedResponse|JsonResponse
    {
        $orderModel = $this->findOrder($order);
        if (! $orderModel || ! $this->canView($request, $orderModel)) {
            return response()->json(['error' => 'Order not found.'], 404);
        }

        $payload = json_encode($this->present($orderModel->loadMissing(['items', 'statusHistory', 'pickupWindow', 'event'])), JSON_UNESCAPED_SLASHES);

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

    public function modify(Request $request, string $order): JsonResponse
    {
        $orderModel = Order::withoutGlobalScopes()->whereKey($order)->first();
        $user = $request->user();
        // Only the customer who placed the order (or a system admin) modifies it here; hosts use
        // the operations endpoints for corrections.
        if (! $orderModel || ! $this->orders->isUserAuthorizedForOrder($orderModel, $user)) {
            return response()->json(['error' => 'Order not found.'], 404);
        }

        $data = $request->validate([
            'items' => ['sometimes', 'array', 'max:60'],
            'items.*.order_item_id' => ['nullable', 'string', 'max:64'],
            'items.*.menu_item_id' => ['nullable', 'string', 'max:64'],
            'items.*.quantity' => ['required', 'integer', 'min:0', 'max:20'],
            'items.*.selected_choices' => ['nullable', 'array'],
            'items.*.removed_ingredients' => ['nullable', 'array', 'max:30'],
            'items.*.removed_ingredients.*' => ['string', 'max:60'],
            'items.*.custom_donation_amount' => ['nullable'],
            'items.*.special_instructions' => ['nullable', 'string', 'max:300'],
            'pickup_window' => ['sometimes', 'nullable', 'string', 'max:11'],
            'dietary_requirements' => ['sometimes', 'nullable', 'array', 'max:20'],
            'dietary_requirements.*' => ['string', 'max:40'],
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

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

    private function canView(Request $request, Order $order): bool
    {
        $user = $request->user();
        if ($this->orders->isUserAuthorizedForOrder($order, $user)) {
            return true;
        }
        $caps = $this->operations->capabilities($user, $order);

        return $caps['verify'] || $caps['collect'] || $caps['scan'];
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
