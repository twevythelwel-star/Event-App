<?php

namespace App\Http\Controllers\Api;

use App\Enums\AccountType;
use App\Exceptions\SecurityException;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\CancellationRequest;
use App\Models\CashPayment;
use App\Models\HandoverAuditLog;
use App\Models\NotificationLog;
use App\Models\Order;
use App\Models\OrderAdjustment;
use App\Models\User;
use App\Services\CancellationService;
use App\Services\CashLedgerService;
use App\Services\OrderOperationsService;
use App\Support\AdminAuthorization;
use App\Support\Currency;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Host order verification, cash ledger, refunds and event-day staff scanner endpoints for the single-page app.
 */
class OrderOperationsController extends Controller
{
    /** Payment and contact fields withheld from staff who cannot verify payments (e.g. ticket checkers, food stations). */
    private const PAYMENT_FIELDS = [
        'customerPhone',
        'email',
        'paymentReference',
        'senderName',
        'verifiedBy',
        'rejectionReason',
        'refunds',
        'refundDetails',
        'cancellation',
    ];

    public function __construct(
        protected OrderOperationsService $operations,
        protected CashLedgerService $cash
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $orders = $this->operations->operableOrdersQuery($user)
            ->paginate(min(100, max(10, (int) $request->query('per_page', 50))))->withQueryString();
        $capabilityCache = [];

        return response()->json([
            'data' => $orders->getCollection()->map(function (Order $order) use ($user, $request, &$capabilityCache) {
                $key = $order->organizer_id.'|'.$order->event_id;
                $capabilities = $capabilityCache[$key] ??= $this->operations->capabilities($user, $order);

                return $this->present($user, $order, $request, $capabilities);
            })->values(),
            'pagination' => ['current_page' => $orders->currentPage(), 'last_page' => $orders->lastPage(), 'per_page' => $orders->perPage(), 'total' => $orders->total()],
        ]);
    }

    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:100']]);
        $order = $this->operations->findByCode($request->user(), $data['code']);

        // Orders the user cannot operate on look identical to unknown codes
        if (! $order || ! $this->operations->capabilities($request->user(), $order)['scan']) {
            return response()->json(['error' => 'No ticket found for that code at your events.'], 404);
        }

        return response()->json(['data' => $this->present($request->user(), $order, $request)]);
    }

    public function updatePayment(Request $request, string $orderId): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(OrderOperationsService::MANUAL_PAYMENT_STATUSES)],
            'amount_paid' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
            'rejection_reason' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->run($request, $orderId, fn (User $user, Order $order) => $this->operations->updatePaymentStatus($user, $order, $data));
    }

    public function updateFulfillment(Request $request, string $orderId): JsonResponse
    {
        $data = $request->validate([
            'fulfillment_status' => ['required', Rule::in(OrderOperationsService::FULFILLMENT_STATUSES)],
        ]);

        return $this->run($request, $orderId, fn (User $user, Order $order) => $this->operations->updateFulfillmentStatus($user, $order, $data['fulfillment_status']));
    }

    public function handover(Request $request, string $orderId, string $itemId): JsonResponse
    {
        $data = $request->validate([
            'quantity_delta' => ['required', 'integer', 'between:-100,100', 'not_in:0'],
            'station' => ['nullable', 'string', 'max:64'],
            'action_type' => ['nullable', Rule::in(['collection', 'reversal', 'supervisor_override'])],
            'override_reason' => ['nullable', 'string', 'max:500'],
            'supervisor_name' => ['nullable', 'string', 'max:120'],
        ]);

        $auditEntry = null;
        $response = $this->run($request, $orderId, function (User $user, Order $order) use ($itemId, $data, &$auditEntry) {
            $result = $this->operations->recordHandover($user, $order, $itemId, (int) $data['quantity_delta'], $data);
            $auditEntry = $result['audit'];

            return $result['order'];
        });

        if ($auditEntry instanceof HandoverAuditLog) {
            $payload = $response->getData(true);
            $payload['audit'] = $this->presentAudit($auditEntry);
            $response->setData($payload);
        }

        return $response;
    }

    public function close(Request $request, string $orderId): JsonResponse
    {
        $data = $request->validate([
            'station' => ['nullable', 'string', 'max:64'],
        ]);

        return $this->run($request, $orderId, fn (User $user, Order $order) => $this->operations->closeOrder($user, $order, $data['station'] ?? null));
    }

    public function notifications(Request $request): JsonResponse
    {
        $logs = $this->operations->notificationsQuery($request->user())
            ->paginate(min(100, max(10, (int) $request->query('per_page', 50))))->withQueryString();

        return response()->json(['data' => $logs->getCollection()->map(fn (NotificationLog $log) => $this->presentNotification($log))->values(),
            'pagination' => ['current_page' => $logs->currentPage(), 'last_page' => $logs->lastPage(), 'per_page' => $logs->perPage(), 'total' => $logs->total()]]);
    }

    public function retryNotification(Request $request, string $logId): JsonResponse
    {
        return $this->runMoney($request, fn (User $user) => [
            'data' => $this->presentNotification($this->operations->retryNotification($user, $logId)),
        ]);
    }

    public function sendReminders(Request $request, string $eventId): JsonResponse
    {
        return $this->runMoney($request, fn (User $user) => [
            'reminded' => $this->operations->sendEventReminders($user, $eventId),
        ]);
    }

    /**
     * Message in the SPA's NotificationLogEntry shape.
     */
    private function presentNotification(NotificationLog $log): array
    {
        return [
            'id' => $log->id,
            'organizerId' => $log->organizer_id,
            'orderId' => $log->order_id,
            'orderNumber' => $log->order_number,
            'customerName' => $log->customer_name,
            'recipient' => $log->recipient,
            'channel' => $log->channel,
            'trigger' => $log->trigger,
            'title' => $log->title,
            'message' => $log->message,
            'emailSubject' => $log->email_subject,
            'status' => $log->status,
            'provider' => $log->provider,
            'sentAt' => ($log->sent_at ?? $log->queued_at ?? $log->created_at)?->toIso8601String(),
            'createdAt' => $log->created_at?->toIso8601String(),
            'deliveredAt' => $log->delivered_at?->toIso8601String(),
            'failureReason' => $log->failure_reason,
            'retryCount' => (int) $log->retry_count,
            'idempotencyKey' => $log->idempotency_key,
            'providerMessageId' => $log->provider_message_id,
            'retrySuppressed' => (bool) $log->retry_suppressed,
            'attempts' => $log->attempts_history ?? [],
        ];
    }

    public function cashLedger(Request $request): JsonResponse
    {
        $rows = $this->cash->ledgerQuery($request->user())
            ->paginate(min(100, max(10, (int) $request->query('per_page', 50))))->withQueryString();

        return response()->json(['data' => $rows->getCollection()->map(fn (CashPayment $row) => $this->presentCash($row))->values(),
            'pagination' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total()]]);
    }

    public function recordCash(Request $request): JsonResponse
    {
        $data = $request->validate([
            'order_id' => ['nullable', 'string'],
            'event_id' => ['nullable', 'string', 'required_without:order_id'],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'max:32'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:10000000'],
            'currency' => ['nullable', Rule::in(Currency::supportedCodes())],
            'received_at' => ['nullable', 'date', 'before_or_equal:now'],
            'received_from' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->runMoney($request, function (User $user) use ($data, $request) {
            $result = $this->cash->recordReceipt($user, $data);

            return [
                'receipt' => $this->presentCash($result['receipt']),
                'order' => $result['order'] ? $this->present($user, $result['order'], $request) : null,
            ];
        }, 201);
    }

    public function reverseCash(Request $request, string $receiptId): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['required', 'string', 'max:500'],
            'refund_reference' => ['sometimes', 'nullable', 'string', 'max:128'],
        ]);

        return $this->runMoney($request, function (User $user) use ($data, $receiptId, $request) {
            $result = $this->cash->reverseReceipt($user, $receiptId, (string) $data['amount'], $data['reason'], $data['refund_reference'] ?? null);

            return [
                'reversal' => $this->presentCash($result['reversal']),
                'order' => $result['order'] ? $this->present($user, $result['order'], $request) : null,
            ];
        }, 201);
    }

    public function refund(Request $request, string $orderId): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['required', 'string', 'max:500'],
            'refund_reference' => ['required', 'string', 'max:128'],
        ]);

        return $this->runMoney($request, fn (User $user) => [
            'data' => $this->present($user, $this->cash->refundOrder($user, $orderId, (string) $data['amount'], $data['reason'], $data['refund_reference'] ?? null), $request),
        ]);
    }

    public function cancellationRequests(Request $request, CancellationService $cancellations): JsonResponse
    {
        $user = $request->user();
        $capabilityCache = [];
        $orderIdsSubquery = $this->operations->operableOrdersQuery($user)->reorder()->select('orders.id');
        $rows = CancellationRequest::with([
            'order' => fn ($q) => $q->withoutGlobalScopes()->with([
                'event' => fn ($eq) => $eq->withoutGlobalScopes(),
                'items',
                'cancellationRequests',
                'payments',
                'adjustments' => fn ($aq) => $aq->where('type', OrderAdjustment::TYPE_REFUND)->oldest('occurred_at'),
            ]),
            'requester',
        ])
            ->whereIn('order_id', $orderIdsSubquery)
            ->where('status', (string) $request->query('status', 'pending'))
            ->latest('requested_at')
            ->limit(500)
            ->get()
            ->filter(function (CancellationRequest $row) use ($user, &$capabilityCache) {
                if (! $row->order) {
                    return false;
                }
                $key = $row->order->organizer_id.'|'.$row->order->event_id;
                $caps = $capabilityCache[$key] ??= $this->operations->capabilities($user, $row->order);

                return $caps['refund']
                    || ($user->hasRole(AccountType::ADMINISTRATOR)
                        && AdminAuthorization::organizerInScope($user, $row->order->organizer_id)
                        && Gate::forUser($user)->allows(AdminAuthorization::PAYMENTS_VIEW));
            })
            ->values();

        return response()->json(['data' => $rows->map(fn ($row) => [
            'id' => $row->id, 'status' => $row->status, 'customerReason' => $row->customer_reason,
            'reviewReason' => $row->review_reason, 'requestedAt' => $row->requested_at?->toIso8601String(),
            'order' => $row->order ? ['id' => $row->order->id, 'orderNumber' => $row->order->order_number,
                'eventTitle' => $row->order->event?->title, 'customerName' => $row->order->customer_name,
                'status' => $row->order->status, 'totalMinor' => (int) $row->order->total_minor,
                'amountPaidMinor' => (int) $row->order->amount_paid_minor, 'refundedMinor' => (int) $row->order->refunded_minor,
                'currency' => $row->order->currency, 'refunds' => $row->order->adjustments
                    ->map(fn ($adjustment) => ['amountMinor' => (int) $adjustment->amount_minor, 'currency' => $adjustment->currency,
                        'reason' => $adjustment->reason, 'reference' => $adjustment->metadata['manual_refund_reference'] ?? null,
                        'refundedAt' => $adjustment->occurred_at?->toIso8601String(), 'refundedBy' => $adjustment->actor_name])->values(),
                'cancellation' => $cancellations->statusFor($row->order)] : null,
        ])->values()]);
    }

    public function reviewCancellation(Request $request, string $cancellationId, CancellationService $cancellations): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['approved', 'rejected'])], 'reason' => ['required', 'string', 'max:500']]);

        return $this->runMoney($request, function (User $user) use ($cancellationId, $cancellations, $data) {
            $reviewed = $cancellations->review($user, CancellationRequest::findOrFail($cancellationId), $data['decision'], $data['reason']);

            return ['data' => ['id' => $reviewed->id, 'status' => $reviewed->status,
                'reviewReason' => $reviewed->review_reason, 'reviewedAt' => $reviewed->reviewed_at?->toIso8601String()]];
        });
    }

    /**
     * Run a cash/refund operation and translate domain errors to HTTP.
     */
    private function runMoney(Request $request, callable $operation, int $status = 200): JsonResponse
    {
        try {
            return response()->json($operation($request->user()), $status);
        } catch (ModelNotFoundException $e) {
            return response()->json(['error' => $e->getMessage()], 404);
        } catch (SecurityException $e) {
            return response()->json(['error' => $e->getMessage()], 403);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    /**
     * Ledger row in the SPA's CashPaymentRecord shape.
     */
    private function presentCash(CashPayment $row): array
    {
        return [
            'id' => $row->id,
            'organizerId' => $row->organizer_id,
            'eventId' => $row->event_id,
            'transactionType' => $row->transaction_type,
            'receiptNumber' => $row->receipt_number,
            'customerName' => $row->customer_name,
            'customerPhone' => $row->customer_phone,
            'eventName' => $row->event_name,
            'orderId' => $row->order_id,
            'orderNumber' => $row->order_number,
            'ticketCode' => $row->ticket_code,
            'amount' => $row->money('amount_minor')->toMajorNumber(),
            'amountMinor' => (int) $row->amount_minor,
            'currency' => $row->currency,
            'receivedAt' => $row->received_at?->toIso8601String(),
            'receivedBy' => $row->received_by,
            'notes' => $row->notes,
            'originalRecordId' => $row->original_record_id,
            'reversalOfId' => $row->reversal_of_id,
            'reversalReason' => $row->reversal_reason,
            'reversalAuthorizedBy' => $row->reversal_authorized_by,
            'createdAt' => $row->created_at?->toIso8601String(),
        ];
    }

    /**
     * Resolve the order within the user's reach, run the operation and translate domain errors to HTTP.
     */
    private function run(Request $request, string $orderId, callable $operation): JsonResponse
    {
        $user = $request->user();
        $order = $this->operations->operableOrdersQuery($user)->whereKey($orderId)->first();

        if (! $order) {
            return response()->json(['error' => 'Order not found.'], 404);
        }

        try {
            $updated = $operation($user, $order);
        } catch (SecurityException $e) {
            return response()->json(['error' => $e->getMessage()], 403);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->present($user, $updated, $request)]);
    }

    private function present(User $user, Order $order, Request $request, ?array $capabilities = null): array
    {
        $capabilities ??= $this->operations->capabilities($user, $order);
        $data = (new OrderResource($order))->resolve($request);
        unset($data['secureTicketToken']);

        if (! $capabilities['verify']) {
            foreach (self::PAYMENT_FIELDS as $field) {
                unset($data[$field]);
            }
        }
        $data['capabilities'] = $capabilities;

        return $data;
    }

    private function presentAudit(HandoverAuditLog $log): array
    {
        return [
            'id' => $log->id,
            'organizerId' => $log->organizer_id,
            'orderId' => $log->order_id,
            'orderNumber' => $log->order_number,
            'ticketCode' => $log->ticket_code,
            'customerName' => $log->customer_name,
            'itemName' => $log->item_name,
            'itemCategory' => $log->item_category,
            'quantityCollected' => $log->quantity_collected,
            'remainingQuantity' => $log->remaining_quantity,
            'timestamp' => (string) $log->timestamp,
            'staffName' => $log->staff_name,
            'station' => $log->station,
            'actionType' => $log->action_type,
            'overrideReason' => $log->override_reason,
            'supervisorName' => $log->supervisor_name,
        ];
    }
}
