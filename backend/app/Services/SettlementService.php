<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\FeeBreakdown;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Settlement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Records the settlement position of every succeeded processor payment: gross collected,
 * the itemised fees taken and the net amount the organizer is owed, plus when it becomes
 * eligible and when the next payout run is expected.
 *
 * Only processor-backed payments (Payment rows such as Stripe/PayPal) are settled here —
 * cash and manual transfers are already in the host's hands. Recording is idempotent per
 * payment and the figures are frozen at record time.
 */
class SettlementService
{
    /** Providers whose payments are settled by the platform. Anything else is ignored. */
    private const SETTLED_PROVIDERS = ['stripe', 'paypal'];

    public static function payoutDelayDays(): int
    {
        return max(0, (int) config('payments.settlement.payout_delay_days', 2));
    }

    /**
     * Create (or return the existing) settlement for one payment. Returns null when the
     * payment is not in a settleable state.
     */
    public function recordForPayment(Payment $payment, ?User $actor = null): ?Settlement
    {
        if (! $this->isSettleable($payment)) {
            return null;
        }

        return DB::transaction(function () use ($payment, $actor) {
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $existing = Settlement::withoutGlobalScopes()->where('payment_id', $locked->id)->first();
            if ($existing) {
                return $existing; // idempotent: webhooks and reconciliation may both fire
            }
            if (! $this->isSettleable($locked)) {
                return null;
            }

            $order = Order::withoutGlobalScopes()->find($locked->order_id);
            $gross = (int) ($locked->amount_received_minor ?: $locked->amount_minor);
            $currency = strtoupper((string) $locked->currency);

            [$fees, $breakdowns] = $this->computeFees($gross, $currency);
            $net = max(0, $gross - $fees);

            $eligibleAt = $locked->succeeded_at
                ? CarbonImmutable::instance($locked->succeeded_at)->addDays(self::payoutDelayDays())
                : CarbonImmutable::now()->addDays(self::payoutDelayDays());
            $expectedPayoutAt = PayoutService::nextRunDate($eligibleAt);

            $settlement = Settlement::create([
                'payment_id' => $locked->id,
                'order_id' => $locked->order_id,
                'organizer_id' => $locked->organizer_id,
                'event_id' => $order?->event_id,
                'status' => Settlement::PENDING,
                'gross_amount_minor' => $gross,
                'fees_minor' => $fees,
                'net_amount_minor' => $net,
                'currency' => $currency,
                'eligible_at' => $eligibleAt,
                'expected_payout_at' => $expectedPayoutAt,
                'metadata' => [
                    'provider' => $locked->provider,
                    'method' => $locked->method,
                    'provider_reference' => $locked->provider_reference,
                ],
            ]);

            foreach ($breakdowns as $line) {
                FeeBreakdown::create($line + [
                    'settlement_id' => $settlement->id,
                    'payment_id' => $locked->id,
                    'organizer_id' => $locked->organizer_id,
                    'currency' => $currency,
                ]);
            }

            AuditLogService::log(
                action: 'settlement_recorded',
                targetEntity: 'settlements',
                targetId: (string) $settlement->id,
                details: "Settlement recorded for payment {$locked->provider_reference}: {$currency} gross {$gross}, fees {$fees}, net {$net} minor units; eligible {$eligibleAt->toDateTimeString()}.",
                actor: $actor,
                organizerId: (string) $locked->organizer_id,
                eventId: $order?->event_id ? (string) $order->event_id : null,
            );

            return $settlement;
        }, 3);
    }

    /**
     * Settle every succeeded processor payment on an order. Called after payment state
     * changes (webhook, reconciliation, admin verification) so partial payments each get
     * their own settlement.
     */
    public function syncForOrder(string $orderId): int
    {
        $count = 0;
        Payment::query()->where('order_id', $orderId)->where('status', Payment::SUCCEEDED)->get()
            ->each(function (Payment $payment) use (&$count) {
                try {
                    if ($this->recordForPayment($payment) !== null) {
                        $count++;
                    }
                } catch (\Throwable $e) {
                    // A settlement problem must never roll back or fail the payment flow.
                    Log::error('settlements.record_failed', [
                        'payment_id' => $payment->id, 'exception' => $e::class,
                    ]);
                }
            });

        return $count;
    }

    /** Safe entry point for callers outside a transaction boundary. */
    public static function syncForOrderSafely(string $orderId): void
    {
        try {
            app(self::class)->syncForOrder($orderId);
        } catch (\Throwable $e) {
            Log::warning('settlements.sync_failed', ['order_id' => $orderId, 'exception' => $e::class]);
        }
    }

    /**
     * Move pending settlements whose payout delay has elapsed into processing so the payout
     * generator can batch them. Returns the number transitioned.
     */
    public function releaseEligible(?\DateTimeInterface $asOf = null): int
    {
        $asOf = $asOf ?? now();
        $ids = Settlement::withoutGlobalScopes()
            ->where('status', Settlement::PENDING)
            ->whereNotNull('eligible_at')
            ->where('eligible_at', '<=', $asOf)
            ->pluck('id');

        if ($ids->isEmpty()) {
            return 0;
        }

        return Settlement::withoutGlobalScopes()->whereIn('id', $ids)->update(['status' => Settlement::PROCESSING]);
    }

    /**
     * Cancel the settlement when its payment stops being settled money (refund or failure).
     * A settlement already inside a completed payout is left untouched — that money moved.
     */
    public function cancelForPayment(Payment $payment, string $reason): void
    {
        Settlement::withoutGlobalScopes()->where('payment_id', $payment->id)
            ->whereIn('status', [Settlement::PENDING, Settlement::PROCESSING])
            ->update(['status' => Settlement::CANCELLED]);

        AuditLogService::log(
            action: 'settlement_cancelled',
            targetEntity: 'payments',
            targetId: (string) $payment->id,
            details: "Settlement cancelled for payment {$payment->provider_reference}: {$reason}",
            organizerId: $payment->organizer_id ? (string) $payment->organizer_id : null,
        );
    }

    private function isSettleable(Payment $payment): bool
    {
        return $payment->status === Payment::SUCCEEDED
            && in_array(strtolower((string) $payment->provider), self::SETTLED_PROVIDERS, true)
            && (int) ($payment->amount_received_minor ?: $payment->amount_minor) > 0;
    }

    /**
     * Itemised fees in minor units. Returns [total_fees, breakdown_rows].
     *
     * @return array{0:int, 1:array<int, array{category:string, label:string, basis_minor:int, rate_bp:?int, amount_minor:int}>}
     */
    private function computeFees(int $gross, string $currency): array
    {
        $rows = [];

        $platformBp = max(0, (int) config('payments.settlement.platform_fee_bp', 0));
        $platformFee = self::percentOf($gross, $platformBp);
        if ($platformFee > 0) {
            $rows[] = [
                'category' => FeeBreakdown::PLATFORM_FEE,
                'label' => 'EventBite platform fee',
                'basis_minor' => $gross,
                'rate_bp' => $platformBp,
                'amount_minor' => $platformFee,
            ];
        }

        $processingBp = max(0, (int) config('payments.settlement.processing_fee_bp', 0));
        $processingFixed = max(0, (int) config('payments.settlement.processing_fee_fixed_minor', 0));
        $processingFee = min($gross, self::percentOf($gross, $processingBp) + $processingFixed);
        if ($processingFee > 0) {
            $rows[] = [
                'category' => FeeBreakdown::PAYMENT_PROCESSING_FEE,
                'label' => 'Payment processing fee',
                'basis_minor' => $gross,
                'rate_bp' => $processingBp,
                'amount_minor' => $processingFee,
            ];
        }

        $settlementCurrency = strtoupper((string) config('payments.settlement.settlement_currency', 'USD'));
        $conversionBp = max(0, (int) config('payments.settlement.currency_conversion_fee_bp', 0));
        if ($conversionBp > 0 && $currency !== $settlementCurrency) {
            $conversionFee = self::percentOf($gross, $conversionBp);
            if ($conversionFee > 0) {
                $rows[] = [
                    'category' => FeeBreakdown::CURRENCY_CONVERSION_FEE,
                    'label' => "Currency conversion ({$currency} to {$settlementCurrency})",
                    'basis_minor' => $gross,
                    'rate_bp' => $conversionBp,
                    'amount_minor' => $conversionFee,
                ];
            }
        }

        $total = array_sum(array_column($rows, 'amount_minor'));

        return [min($total, $gross), $rows];
    }

    /** basis points of a minor-unit amount, rounded half-up to the nearest minor unit. */
    private static function percentOf(int $amount, int $bp): int
    {
        if ($amount <= 0 || $bp <= 0) {
            return 0;
        }

        return intdiv($amount * $bp + 5000, 10000);
    }
}
