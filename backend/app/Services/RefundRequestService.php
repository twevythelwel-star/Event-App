<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AccountType;
use App\Models\Order;
use App\Models\OrderAdjustment;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\Checkout\StockReturnService;
use App\Services\Notifications\NotificationService;
use App\Services\Payments\StripeConnectService;
use App\Support\AdminAuthorization;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Customer refund requests: the attendee asks for money back on a paid order, the
 * organizer approves or denies, and approval executes the refund — through Stripe when
 * the order was paid online, or through the existing manual refund ledger (CashLedgerService)
 * which records the completed refund the organizer made on their own channel.
 */
final class RefundRequestService
{
    public function __construct(
        private readonly CashLedgerService $cashLedger,
        private readonly OrderOperationsService $operations,
    ) {}

    /** Whether the user may act on this order (same rule checkout uses). */
    private function ownsOrder(Order $order, User $user): bool
    {
        return app(OrderPlacementService::class)->isUserAuthorizedForOrder($order, $user);
    }

    /** Outstanding paid amount still refundable on the order (minor units). */
    public function refundableMinor(Order $order): int
    {
        return max(0, (int) $order->amount_paid_minor - (int) $order->refunded_minor);
    }

    /** Why a refund request can't be made for this order, or null when it can. */
    public function ineligibilityReason(Order $order): ?string
    {
        if (in_array($order->status, ['refunded', 'cancelled', 'rejected', 'expired'], true)) {
            return 'This order can no longer be refunded.';
        }
        if ($this->refundableMinor($order) <= 0) {
            return 'There is no paid amount left to refund on this order.';
        }
        if (RefundRequest::where('order_id', $order->id)->whereIn('status', RefundRequest::OPEN)->exists()) {
            return 'A refund request for this order is already open.';
        }
        if ($order->checked_in_at !== null) {
            return 'This ticket was already used at the gate.';
        }

        return null;
    }

    /** @return array<int, RefundRequest> */
    public function requestsForOrder(Order $order): array
    {
        return RefundRequest::where('order_id', $order->id)->latest('created_at')->get()->all();
    }

    /** Create a pending refund request for the order's owner. */
    public function request(User $customer, Order $order, ?int $amountMinor, string $reason): RefundRequest
    {
        if (! $this->ownsOrder($order, $customer)
            && ! $customer->hasRole(AccountType::SYSTEM_ADMIN)) {
            throw new OrderPlacementException('This order belongs to another account.');
        }

        return $this->store($order, $customer, $amountMinor, $reason);
    }

    /**
     * Guest checkout buyers have no account; the private tracking token is the
     * credential (the controller re-validates it on every call). The request is
     * stored with user_id null and reviewed by the organizer like any other.
     */
    public function requestForGuest(Order $order, ?int $amountMinor, string $reason): RefundRequest
    {
        return $this->store($order, null, $amountMinor, $reason);
    }

    private function store(Order $order, ?User $customer, ?int $amountMinor, string $reason): RefundRequest
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new OrderPlacementException('Please give a short reason for the refund request.');
        }
        if (($why = $this->ineligibilityReason($order)) !== null) {
            throw new OrderPlacementException($why);
        }

        $refundable = $this->refundableMinor($order);
        if ($amountMinor !== null && ($amountMinor <= 0 || $amountMinor > $refundable)) {
            throw new OrderPlacementException('The refund amount must be more than zero and at most the amount paid.');
        }

        return DB::transaction(function () use ($order, $customer, $amountMinor, $reason) {
            $locked = Order::withoutGlobalScopes()->lockForUpdate()->findOrFail($order->id);
            if (($why = $this->ineligibilityReason($locked)) !== null) {
                throw new OrderPlacementException($why);
            }

            return RefundRequest::create([
                'order_id' => $locked->id,
                'user_id' => $customer?->id,
                'organizer_id' => $locked->organizer_id,
                'amount_minor' => $amountMinor ?? $this->refundableMinor($locked),
                'currency' => $locked->currency,
                'reason' => $reason,
                'status' => RefundRequest::PENDING,
            ]);
        }, 3);
    }

    /** Customer cancels their own still-pending request. */
    public function cancel(User $customer, RefundRequest $request): RefundRequest
    {
        if ((int) $request->user_id !== (int) $customer->id && ! $customer->hasRole(AccountType::SYSTEM_ADMIN)) {
            throw new OrderPlacementException('This refund request belongs to another account.');
        }
        if ($request->status !== RefundRequest::PENDING) {
            throw new OrderPlacementException('Only a pending refund request can be cancelled.');
        }

        $request->forceFill(['status' => RefundRequest::CANCELLED])->save();

        return $request->fresh();
    }

    /**
     * Organizer decision. 'approved' executes the refund (provider or manual ledger);
     * 'denied' records the reason. Returns the updated request.
     */
    public function review(User $actor, RefundRequest $request, string $decision, string $reason, ?int $amountMinor = null): RefundRequest
    {
        if (! in_array($decision, ['approved', 'denied'], true)) {
            throw new OrderPlacementException('Invalid refund decision.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new OrderPlacementException('Please give a reason for your decision.');
        }

        $order = Order::withoutGlobalScopes()->findOrFail($request->order_id);
        $canReview = $this->operations->capabilities($actor, $order)['refund']
            || ($actor->hasRole(AccountType::ADMINISTRATOR)
                && AdminAuthorization::organizerInScope($actor, $order->organizer_id)
                && Gate::forUser($actor)->allows(AdminAuthorization::PAYMENTS_VIEW));
        abort_unless($canReview, 403);

        if ($request->status !== RefundRequest::PENDING) {
            throw new OrderPlacementException('This refund request has already been reviewed.');
        }

        if ($decision === 'denied') {
            $request->forceFill([
                'status' => RefundRequest::DENIED,
                'decision_reason' => $reason,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
            ])->save();
            NotificationService::notifyOrder($order, 'refund_completed', ['amount' => 0], 'denied-'.$request->id);

            return $request->fresh();
        }

        // Provider-paid orders refund through Stripe. The HTTP call happens BEFORE the
        // ledger transaction so row locks are never held across a network request.
        // StripeConnectService uses a deterministic idempotency key, so a retry of this
        // same review returns the same refund instead of moving money twice.
        $providerPayment = Payment::where('order_id', $order->id)
            ->where('status', Payment::SUCCEEDED)->where('provider', 'stripe')->latest()->first();
        $refundId = null;
        $amount = $amountMinor ?? (int) $request->amount_minor;

        if ($providerPayment) {
            if ($amount <= 0 || $amount > $this->refundableMinor($order)) {
                throw new OrderPlacementException('The refund amount is no longer available on this order.');
            }
            $refundId = app(StripeConnectService::class)
                ->refundPayment($providerPayment, $amount, 'Refund request '.$request->id.': '.$reason);
        }

        try {
            return DB::transaction(function () use ($actor, $request, $order, $reason, $amountMinor, $providerPayment, $refundId) {
                $lockedRequest = RefundRequest::lockForUpdate()->findOrFail($request->id);
                if ($lockedRequest->status !== RefundRequest::PENDING) {
                    throw new OrderPlacementException('This refund request has already been reviewed.');
                }
                $lockedOrder = Order::withoutGlobalScopes()->lockForUpdate()->findOrFail($order->id);

                $amount = $amountMinor ?? (int) $lockedRequest->amount_minor;
                $refundableNow = $this->refundableMinor($lockedOrder);
                if ($amount <= 0 || $amount > $refundableNow) {
                    throw new OrderPlacementException('The refund amount is no longer available on this order.');
                }

                if ($providerPayment) {

                    $adjustment = OrderAdjustment::create([
                        'order_id' => $lockedOrder->id,
                        'payment_id' => $providerPayment->id,
                        'organizer_id' => $lockedOrder->organizer_id,
                        'type' => OrderAdjustment::TYPE_REFUND,
                        'amount_minor' => $amount,
                        'currency' => $lockedOrder->currency,
                        'reason' => 'Approved refund request: '.$reason,
                        'actor_user_id' => $actor->id,
                        'actor_name' => $actor->name,
                        'metadata' => ['refund_request_id' => $lockedRequest->id, 'provider_refund_id' => $refundId],
                        'occurred_at' => now(),
                    ]);

                    $lockedOrder->refunded_minor = (int) $lockedOrder->refunded_minor + $amount;
                    if ((int) $lockedOrder->refunded_minor >= (int) $lockedOrder->amount_paid_minor && $lockedOrder->status !== 'refunded') {
                        $lockedOrder->status = 'refunded';
                        app(StockReturnService::class)->returnForRefund($lockedOrder);
                    } elseif ((int) $lockedOrder->refunded_minor > 0 && $lockedOrder->status === 'paid') {
                        $lockedOrder->status = 'partially_refunded';
                    }
                    $lockedOrder->save();

                    $paymentGross = (int) ($providerPayment->amount_received_minor ?: $providerPayment->amount_minor);
                    $settlements = app(SettlementService::class);
                    if ((int) $lockedOrder->refunded_minor >= $paymentGross) {
                        $settlements->cancelForPayment(
                            $providerPayment,
                            "Approved refund request {$lockedRequest->id} ({$refundId}): {$reason}"
                        );
                    } else {
                        $settlements->adjustOrCancelForRefund(
                            $providerPayment,
                            (int) $lockedOrder->refunded_minor,
                            "Approved partial refund request {$lockedRequest->id} ({$refundId}): {$reason}"
                        );
                    }

                    $lockedRequest->forceFill([
                        'status' => RefundRequest::COMPLETED,
                        'decision_reason' => $reason,
                        'reviewed_by' => $actor->id,
                        'reviewed_at' => now(),
                        'provider_reference' => $refundId,
                    ])->save();

                    NotificationService::notifyOrder($lockedOrder->fresh(), 'refund_completed',
                        ['amount' => Money::ofMinor($amount, $lockedOrder->currency)->toDecimalString()],
                        (string) $adjustment->id);

                    AuditLogService::log(
                        action: 'refund_request_completed',
                        targetEntity: 'refund_requests',
                        targetId: (string) $lockedRequest->id,
                        details: "Refund request approved and {$amount} minor units refunded via Stripe ({$refundId}) for order {$lockedOrder->order_number}.",
                        actor: $actor,
                        organizerId: (string) $lockedOrder->organizer_id,
                        eventId: $lockedOrder->event_id ? (string) $lockedOrder->event_id : null,
                    );
                } else {
                    // Manual refund: the ledger entry requires the organizer's completed-refund
                    // reference; the request id stands in as the auditable link.
                    $this->cashLedger->refundOrder(
                        $actor,
                        (string) $lockedOrder->id,
                        Money::ofMinor($amount, $lockedOrder->currency)->toMajorNumber(),
                        'Approved refund request: '.$reason,
                        'RR-'.strtoupper(substr((string) $lockedRequest->id, 0, 8))
                    );

                    $lockedRequest->forceFill([
                        'status' => RefundRequest::COMPLETED,
                        'decision_reason' => $reason,
                        'reviewed_by' => $actor->id,
                        'reviewed_at' => now(),
                    ])->save();
                }

                return $lockedRequest->fresh();
            }, 3);
        } catch (\Throwable $e) {
            if ($refundId !== null) {
                // Stripe already moved the money but the ledger write failed. The
                // deterministic idempotency key lets a retry reuse this refund; alert
                // operations so the orphaned provider refund is reconciled.
                AuditLogService::log(
                    action: 'refund_provider_orphaned',
                    targetEntity: 'refund_requests',
                    targetId: (string) $request->id,
                    details: "Provider refund {$refundId} succeeded but the ledger transaction failed for refund request {$request->id}: ".$e->getMessage(),
                    actor: $actor,
                    organizerId: (string) $order->organizer_id,
                    eventId: $order->event_id ? (string) $order->event_id : null,
                    outcome: 'failure',
                );
            }

            throw $e;
        }
    }

    /** Refund analytics for a set of organizers (null = all, admin only). */
    public function analytics(?array $organizerIds, int $days = 90): array
    {
        $since = now()->subDays($days);
        $query = RefundRequest::query()->where('created_at', '>=', $since);
        if ($organizerIds !== null) {
            $query->whereIn('organizer_id', $organizerIds);
        }

        $rows = (clone $query)->selectRaw('status, currency, COUNT(*) as count, COALESCE(SUM(amount_minor),0) as amount_minor')
            ->groupBy('status', 'currency')->toBase()->get();

        $byStatus = [];
        $byCurrency = [];
        foreach ($rows as $row) {
            $byStatus[$row->status] = ($byStatus[$row->status] ?? 0) + (int) $row->count;
            $key = $row->status.'|'.$row->currency;
            $byCurrency[$key] = ['status' => $row->status, 'currency' => $row->currency,
                'count' => (int) $row->count, 'amount_minor' => (int) $row->amount_minor];
        }

        return [
            'days' => $days,
            'total' => (int) $rows->sum('count'),
            'by_status' => $byStatus,
            'pending' => $byStatus[RefundRequest::PENDING] ?? 0,
            'completed' => $byStatus[RefundRequest::COMPLETED] ?? 0,
            'denied' => $byStatus[RefundRequest::DENIED] ?? 0,
            'by_currency' => array_values($byCurrency),
        ];
    }
}
