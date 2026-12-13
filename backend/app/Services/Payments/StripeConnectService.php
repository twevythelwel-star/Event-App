<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\Event;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\Payment;
use App\Models\PaymentWebhookEvent;
use App\Models\Payout;
use App\Services\AuditLogService;
use App\Services\Events\EventPurchaseEligibility;
use App\Services\Notifications\NotificationService;
use App\Services\PayoutService;
use App\Services\SettlementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Stripe Connect integration: destination charges into each organizer's connected account,
 * PaymentIntent creation for checkout, signed webhook handling, provider refunds and
 * automated payouts to connected accounts.
 *
 * PCI posture: card numbers never touch EventBite. Stripe.js (Payment Element) sends card
 * details directly to Stripe; the server only ever sees PaymentIntent ids, amounts and statuses.
 * Credentials come from config('payments.stripe.*') (environment only).
 */
final class StripeConnectService
{
    /**
     * How long a delivery may stay "received" before a redelivery may take it over. A worker that
     * dies mid-event leaves its row "received"; past this window the event is treated as abandoned.
     */
    public const WEBHOOK_STALE_MINUTES = 10;

    public function configured(): bool
    {
        return $this->secretKey() !== '';
    }

    public function publishableKey(): string
    {
        return (string) config('payments.stripe.publishable_key', '');
    }

    public function autoPayoutsEnabled(): bool
    {
        return (bool) config('payments.stripe.auto_payouts', false);
    }

    private function secretKey(): string
    {
        return (string) config('payments.stripe.secret_key', '');
    }

    private function apiBase(): string
    {
        return rtrim((string) config('payments.stripe.api_base', 'https://api.stripe.com'), '/');
    }

    // ------------------------------------------------------------------
    // Connect accounts
    // ------------------------------------------------------------------

    /** The organizer's connected account id, creating the Express account on first use. */
    public function connectAccountFor(Organizer $organizer): string
    {
        if ($organizer->stripe_account_id) {
            return (string) $organizer->stripe_account_id;
        }

        $account = $this->post('/v1/accounts', [
            'type' => 'express',
            'country' => 'US',
            'email' => null,
            'capabilities' => ['card_payments' => ['requested' => 'true'], 'transfers' => ['requested' => 'true']],
            'business_type' => 'individual',
            'metadata' => ['eventbite_organizer_id' => (string) $organizer->id],
        ]);

        $accountId = (string) ($account['id'] ?? '');
        if ($accountId === '') {
            throw new RuntimeException('Stripe did not return a connected account id.');
        }

        $organizer->forceFill([
            'stripe_account_id' => $accountId,
            'stripe_connect_status' => $this->connectStatusFromAccount($account),
            'stripe_connect_updated_at' => now(),
        ])->save();

        AuditLogService::log(
            action: 'stripe_connect_account_created',
            targetEntity: 'organizers',
            targetId: (string) $organizer->id,
            details: "Stripe Connect Express account {$accountId} created for organizer.",
            organizerId: (string) $organizer->id,
        );

        return $accountId;
    }

    /** Refresh the stored connect status from Stripe (charges/payouts/details flags). */
    public function refreshConnectStatus(Organizer $organizer): ?string
    {
        if (! $organizer->stripe_account_id) {
            return null;
        }
        $account = $this->get('/v1/accounts/'.rawurlencode($organizer->stripe_account_id));
        $status = $this->connectStatusFromAccount($account);
        $organizer->forceFill(['stripe_connect_status' => $status, 'stripe_connect_updated_at' => now()])->save();

        return $status;
    }

    /**
     * Create a hosted Stripe Connect Express account onboarding (or update) link so the
     * organizer can connect payouts and card capabilities without leaving Settings.
     */
    public function createOnboardingLink(Organizer $organizer, string $returnUrl, string $refreshUrl): string
    {
        if (! $this->configured()) {
            throw new RuntimeException('Stripe is not configured on this platform yet.');
        }

        $accountId = $this->connectAccountFor($organizer);
        $link = $this->post('/v1/account_links', [
            'account' => $accountId,
            'refresh_url' => $refreshUrl,
            'return_url' => $returnUrl,
            'type' => 'account_onboarding',
        ]);

        $url = (string) ($link['url'] ?? '');
        if ($url === '') {
            throw new RuntimeException('Stripe did not return an onboarding link.');
        }

        return $url;
    }

    public function connectStatusFromAccount(array $account): string
    {
        $charges = (bool) data_get($account, 'charges_enabled', false);
        $payouts = (bool) data_get($account, 'payouts_enabled', false);
        $details = (bool) data_get($account, 'details_submitted', false);

        if ($charges && $payouts) {
            return 'enabled';
        }
        if ($details) {
            return 'restricted';
        }

        return 'onboarding';
    }

    // ------------------------------------------------------------------
    // PaymentIntents
    // ------------------------------------------------------------------

    /**
     * Create (or reuse) the PaymentIntent for an unpaid processor order. Returns the
     * Payment row plus the client_secret Stripe.js needs. Card details go straight to
     * Stripe; this server only stores the intent id and its client secret.
     *
     * @return array{payment: Payment, client_secret: string, intent_id: string}
     */
    public function createPaymentIntent(Order $order, string $method = 'card'): array
    {
        if (! $this->configured()) {
            throw new RuntimeException('Stripe is not configured on this platform.');
        }

        $order->loadMissing('event');
        $amountMinor = (int) $order->total_minor - (int) $order->amount_paid_minor;
        if ($amountMinor <= 0) {
            throw new RuntimeException('This order has no outstanding balance.');
        }

        // One open attempt per order+provider: reuse it so a refresh never double-charges.
        $existing = Payment::where('order_id', $order->id)->where('provider', 'stripe')
            ->whereIn('status', Payment::OPEN)->latest()->first();
        if ($existing && ($existing->metadata['client_secret'] ?? null)) {
            return [
                'payment' => $existing,
                'client_secret' => (string) $existing->metadata['client_secret'],
                'intent_id' => (string) $existing->provider_reference,
            ];
        }
        // A payment already started (above) may still finish; a new one never starts once the event is cancelled or
        // over (decision 0014).
        if (($event = Event::withoutGlobalScopes()->find($order->event_id)) !== null) {
            EventPurchaseEligibility::ensureOpen($event);
        }

        $organizer = Organizer::find($order->organizer_id);
        $destination = $organizer?->stripe_account_id;
        $applicationFee = $destination
            ? app(SettlementService::class)->applicationFeeMinor($amountMinor, (string) $order->currency)
            : 0;

        $attempt = Payment::where('order_id', $order->id)->where('provider', 'stripe')->count() + 1;
        $payment = Payment::create([
            'order_id' => $order->id,
            'organizer_id' => $order->organizer_id,
            'provider' => 'stripe',
            'method' => $method === 'cash_app_pay' ? 'cash_app_pay' : 'card',
            'status' => Payment::PENDING,
            'amount_minor' => $amountMinor,
            'currency' => strtoupper((string) $order->currency),
            'idempotency_key' => 'eb-stripe-'.$order->id.'-'.$attempt,
            'metadata' => array_filter([
                'attempt' => $attempt,
                'destination_account' => $destination ?: null,
                'application_fee_minor' => $applicationFee > 0 ? $applicationFee : null,
            ], fn ($v) => $v !== null),
        ]);

        $params = [
            'amount' => $amountMinor,
            'currency' => strtolower((string) $order->currency),
            'automatic_payment_methods' => ['enabled' => 'true'],
            'metadata' => [
                'eventbite_order_id' => (string) $order->id,
                'eventbite_order_number' => (string) $order->order_number,
                'eventbite_payment_id' => (string) $payment->id,
            ],
            'description' => 'EventBite order '.$order->order_number,
        ];
        // Destination charge: funds settle to the organizer's connected account while the platform
        // retains application_fee_amount. Without a connected account the charge stays on the
        // platform account and the settlement pipeline credits the organizer.
        if ($destination) {
            $params['transfer_data'] = ['destination' => $destination];
            if ($applicationFee > 0) {
                $params['application_fee_amount'] = $applicationFee;
            }
        }

        try {
            $intent = $this->post('/v1/payment_intents', $params, [
                'Idempotency-Key' => $payment->idempotency_key,
            ]);
        } catch (\Throwable $e) {
            $payment->forceFill(['status' => Payment::FAILED, 'failure_code' => 'intent_create_failed',
                'failure_message' => substr($e->getMessage(), 0, 255)])->save();
            throw $e;
        }

        $intentId = (string) ($intent['id'] ?? '');
        $clientSecret = (string) ($intent['client_secret'] ?? '');
        if ($intentId === '' || $clientSecret === '') {
            $payment->forceFill(['status' => Payment::FAILED, 'failure_code' => 'invalid_intent_response'])->save();
            throw new RuntimeException('Stripe returned an incomplete PaymentIntent.');
        }

        $payment->forceFill([
            'provider_reference' => $intentId,
            'metadata' => array_merge((array) $payment->metadata, ['client_secret' => $clientSecret]),
            'status' => Payment::PROCESSING,
        ])->save();

        return ['payment' => $payment->fresh(), 'client_secret' => $clientSecret, 'intent_id' => $intentId];
    }

    // ------------------------------------------------------------------
    // Webhooks
    // ------------------------------------------------------------------

    /** Verify the Stripe-Signature header against the raw body. Constant-time, with tolerance. */
    public function verifyWebhookSignature(string $payload, ?string $signatureHeader): bool
    {
        $secret = (string) config('payments.stripe.webhook_secret', '');
        if ($secret === '' || ! $signatureHeader) {
            return false;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $signatureHeader) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't') {
                $timestamp = $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }
        if (! $timestamp || $signatures === []) {
            return false;
        }

        $tolerance = max(30, (int) config('payments.stripe.webhook_tolerance', 300));
        if (abs(time() - (int) $timestamp) > $tolerance) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Apply a signature-verified Stripe event. Idempotent per (provider, event_id): a delivery
     * already applied, ignored or still being processed is answered as a duplicate. A delivery
     * that failed, or was abandoned by a crashed worker, is taken over by the redelivery Stripe
     * sends in response to the 500, so no event is lost after one failed attempt.
     *
     * @return string 'applied'|'duplicate'|'ignored'
     */
    public function handleWebhookEvent(array $event): string
    {
        $provider = 'stripe';
        $eventId = (string) ($event['id'] ?? '');
        $type = (string) ($event['type'] ?? '');
        if ($eventId === '' || $type === '') {
            return 'ignored';
        }

        $record = PaymentWebhookEvent::firstOrCreate(
            ['provider' => $provider, 'event_id' => $eventId],
            ['type' => $type, 'payload_sha256' => hash('sha256', (string) json_encode($event)), 'result' => 'received']
        );
        if (! $record->wasRecentlyCreated && ! $this->claimRetryableDelivery($record)) {
            return 'duplicate';
        }

        try {
            $result = match ($type) {
                'payment_intent.succeeded' => $this->applyPaymentIntent($event['data']['object'] ?? [], succeeded: true),
                'payment_intent.payment_failed', 'payment_intent.canceled' => $this->applyPaymentIntent($event['data']['object'] ?? [], succeeded: false),
                'charge.refunded' => $this->applyChargeRefunded($event['data']['object'] ?? []),
                'account.updated' => $this->applyAccountUpdated($event['data']['object'] ?? []),
                'payout.paid' => $this->applyPayoutEvent($event['data']['object'] ?? [], paid: true),
                'payout.failed' => $this->applyPayoutEvent($event['data']['object'] ?? [], paid: false),
                default => 'ignored',
            };
            $record->forceFill(['result' => $result, 'processed_at' => now(),
                'note' => $result === 'applied' ? null : 'Event type not actionable.'])->save();

            return $result;
        } catch (\Throwable $e) {
            $record->forceFill(['result' => 'failed', 'processed_at' => now(),
                'note' => substr($e->getMessage(), 0, 255)])->save();
            Log::error('payments.webhook.failed', ['provider' => 'stripe', 'event_id' => $eventId, 'type' => $type, 'exception' => $e::class]);
            throw $e;
        }
    }

    /**
     * Take over an earlier delivery that failed or was abandoned. The conditional update is
     * atomic, so when two redeliveries race only one of them reprocesses the event.
     */
    private function claimRetryableDelivery(PaymentWebhookEvent $record): bool
    {
        $claimed = PaymentWebhookEvent::whereKey($record->getKey())
            ->where(function ($query): void {
                $query->where('result', 'failed')
                    ->orWhere(function ($stale): void {
                        $stale->where('result', 'received')
                            ->where('updated_at', '<', now()->subMinutes(self::WEBHOOK_STALE_MINUTES));
                    });
            })
            ->update(['result' => 'received', 'note' => null, 'processed_at' => null, 'updated_at' => now()]);

        if ($claimed === 1) {
            Log::warning('payments.webhook.retrying', ['provider' => 'stripe', 'event_id' => $record->event_id,
                'previous_result' => $record->result]);
        }

        return $claimed === 1;
    }

    /** Mark a PaymentIntent's payment succeeded/failed and move the order accordingly. */
    private function applyPaymentIntent(array $intent, bool $succeeded): string
    {
        $intentId = (string) ($intent['id'] ?? '');
        $payment = Payment::where('provider', 'stripe')->where('provider_reference', $intentId)->first();
        if (! $payment) {
            return 'ignored';
        }

        $orderId = (string) ($intent['metadata']['eventbite_order_id'] ?? '');
        $amount = (int) ($intent['amount'] ?? -1);
        $currency = strtolower((string) ($intent['currency'] ?? ''));
        if ($orderId !== '' && ! hash_equals((string) $payment->order_id, $orderId)) {
            Log::critical('payments.webhook.order_mismatch', ['payment_id' => $payment->id, 'intent' => $intentId]);

            return 'ignored';
        }
        if ($amount !== (int) $payment->amount_minor || $currency !== strtolower((string) $payment->currency)) {
            Log::critical('payments.webhook.amount_mismatch', ['payment_id' => $payment->id, 'intent' => $intentId]);

            return 'ignored';
        }

        return DB::transaction(function () use ($payment, $intent, $succeeded, $intentId): string {
            $lockedPayment = Payment::lockForUpdate()->findOrFail($payment->id);
            if ($lockedPayment->status === Payment::SUCCEEDED) {
                return 'applied'; // already settled (e.g. by reconciliation)
            }

            $order = Order::withoutGlobalScopes()->lockForUpdate()->findOrFail($lockedPayment->order_id);
            $charge = $intent['latest_charge'] ?? null;
            $captureId = is_array($charge) ? (string) ($charge['id'] ?? '') : null;

            if ($succeeded) {
                $received = (int) ($intent['amount_received'] ?? $intent['amount'] ?? 0);
                $lockedPayment->forceFill([
                    'status' => Payment::SUCCEEDED,
                    'amount_received_minor' => $received,
                    'provider_capture_id' => $captureId ?: $lockedPayment->provider_capture_id,
                    'succeeded_at' => now(),
                ])->save();

                $successfulTotal = (int) Payment::where('order_id', $order->id)
                    ->where('status', Payment::SUCCEEDED)->sum('amount_received_minor');
                $order->amount_paid_minor = min((int) $order->total_minor, $successfulTotal);
                if ($successfulTotal >= (int) $order->total_minor) {
                    $order->status = 'paid';
                    $order->verified_at = now();
                    $order->verified_by = 'stripe_webhook';
                } elseif ($successfulTotal > 0) {
                    $order->status = 'partially_paid';
                }
                $order->save();

                SettlementService::syncForOrderSafely((string) $order->id);
                NotificationService::notifyOrder($order->fresh(), 'payment_verified');
                if ($order->status === 'paid') {
                    NotificationService::notifyOrder($order->fresh(), 'ticket_issued');
                }
            } else {
                $lockedPayment->forceFill([
                    'status' => Payment::FAILED,
                    'failure_code' => (string) ($intent['last_payment_error']['code'] ?? 'payment_failed'),
                    'failure_message' => substr((string) ($intent['last_payment_error']['message'] ?? 'Payment failed.'), 0, 255),
                ])->save();
                if (in_array($order->status, ['awaiting_payment', 'payment_submitted', 'partially_paid'], true)) {
                    // Order stays awaiting payment so the customer can retry; no status downgrade of paid orders.
                }
            }

            AuditLogService::log(
                action: 'payment_webhook_'.($succeeded ? 'succeeded' : 'failed'),
                targetEntity: 'payments',
                targetId: (string) $lockedPayment->id,
                details: "Stripe {$intentId} ".($succeeded ? 'succeeded' : 'did not succeed').' for order '.$order->order_number,
                organizerId: (string) $lockedPayment->organizer_id,
                eventId: $order->event_id ? (string) $order->event_id : null,
            );

            return 'applied';
        }, 3);
    }

    private function applyAccountUpdated(array $account): string
    {
        $accountId = (string) ($account['id'] ?? '');
        $organizer = Organizer::where('stripe_account_id', $accountId)->first();
        if (! $organizer) {
            return 'ignored';
        }
        $organizer->forceFill([
            'stripe_connect_status' => $this->connectStatusFromAccount($account),
            'stripe_connect_updated_at' => now(),
        ])->save();

        return 'applied';
    }

    private function applyPayoutEvent(array $payout, bool $paid): string
    {
        $reference = (string) ($payout['id'] ?? '');
        $payoutId = (string) ($payout['metadata']['eventbite_payout_id'] ?? '');
        $record = $payoutId !== '' ? Payout::find($payoutId) : Payout::where('provider_reference', $reference)->first();
        if (! $record) {
            return 'ignored';
        }

        $service = app(PayoutService::class);
        if ($paid) {
            $service->markCompleted($record, $reference);
        } else {
            $service->markFailed($record, (string) ($payout['failure_message'] ?? 'Stripe payout failed.'));
        }

        return 'applied';
    }

    private function applyChargeRefunded(array $charge): string
    {
        $intentId = (string) ($charge['payment_intent'] ?? '');
        $chargeId = (string) ($charge['id'] ?? '');
        $payment = $intentId !== ''
            ? Payment::where('provider', 'stripe')->where('provider_reference', $intentId)->first()
            : null;
        if (! $payment && $chargeId !== '') {
            $payment = Payment::where('provider', 'stripe')->where('provider_capture_id', $chargeId)->first();
        }
        if (! $payment) {
            return 'ignored';
        }

        $amountRefunded = max(0, (int) ($charge['amount_refunded'] ?? 0));
        if ($amountRefunded <= 0) {
            return 'ignored';
        }

        $gross = (int) ($payment->amount_received_minor ?: $payment->amount_minor);
        $settlements = app(SettlementService::class);
        if ($amountRefunded >= $gross) {
            $settlements->cancelForPayment($payment, "Stripe charge.refunded ({$chargeId})");
        } else {
            $settlements->adjustOrCancelForRefund($payment, $amountRefunded, "Stripe partial charge.refunded ({$chargeId})");
        }

        return 'applied';
    }

    // ------------------------------------------------------------------
    // Refunds
    // ------------------------------------------------------------------

    /**
     * Refund (part of) a succeeded Stripe payment. Creates the refund on the platform
     * account; Stripe returns the funds to the original payment method. When the charge
     * was routed to a connected account, reverses the transfer and refunds the application
     * fee proportionally so platform funds are not debited for organizer transfers.
     */
    public function refundPayment(Payment $payment, int $amountMinor, string $reason): string
    {
        if (! $this->configured()) {
            throw new RuntimeException('Stripe is not configured on this platform.');
        }
        if ($payment->provider !== 'stripe' || ! $payment->provider_reference) {
            throw new RuntimeException('This payment cannot be refunded through Stripe.');
        }
        if ($payment->status !== Payment::SUCCEEDED) {
            throw new RuntimeException('Only a succeeded payment can be refunded.');
        }

        $metadata = is_array($payment->metadata) ? $payment->metadata : [];
        $hasDestination = array_key_exists('destination_account', $metadata)
            ? ! empty($metadata['destination_account'])
            : ! empty(Organizer::find($payment->organizer_id)->stripe_account_id);

        $params = [
            'payment_intent' => $payment->provider_reference,
            'amount' => $amountMinor,
            'metadata' => ['eventbite_order_id' => (string) $payment->order_id, 'reason' => substr($reason, 0, 200)],
        ];
        if ($hasDestination) {
            $params['reverse_transfer'] = 'true';
            if ((int) ($metadata['application_fee_minor'] ?? 0) > 0) {
                $params['refund_application_fee'] = 'true';
            }
        }

        $refund = $this->post('/v1/refunds', $params, ['Idempotency-Key' => 'eb-refund-'.$payment->id.'-'.$amountMinor.'-'.substr(hash('sha256', $reason), 0, 12)]);

        $refundId = (string) ($refund['id'] ?? '');
        if ($refundId === '') {
            throw new RuntimeException('Stripe did not return a refund id.');
        }

        return $refundId;
    }

    // ------------------------------------------------------------------
    // Payouts
    // ------------------------------------------------------------------

    /**
     * Send a scheduled payout to the organizer's connected account as a Stripe payout.
     * Requires the connected account to have a payout method (bank/card) on file; Stripe
     * rejects otherwise and the payout is marked failed by the webhook/reconciliation.
     *
     * @return string provider reference (po_...)
     */
    public function dispatchPayout(Payout $payout): string
    {
        if (! $this->configured() || ! $this->autoPayoutsEnabled()) {
            throw new RuntimeException('Automatic Stripe payouts are not enabled.');
        }
        $organizer = Organizer::find($payout->organizer_id);
        if (! $organizer?->stripe_account_id) {
            throw new RuntimeException('Organizer has no connected Stripe account.');
        }

        $result = $this->post('/v1/payouts', [
            'amount' => (int) $payout->net_minor,
            'currency' => strtolower((string) $payout->currency),
            'metadata' => ['eventbite_payout_id' => (string) $payout->id],
        ], [
            'Stripe-Account' => (string) $organizer->stripe_account_id,
            'Idempotency-Key' => 'eb-payout-'.$payout->id,
        ]);

        $reference = (string) ($result['id'] ?? '');
        if ($reference === '') {
            throw new RuntimeException('Stripe did not return a payout id.');
        }

        $payout->forceFill(['provider_reference' => $reference])->save();

        return $reference;
    }

    // ------------------------------------------------------------------
    // HTTP plumbing
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function get(string $path): array
    {
        return $this->request('get', $path);
    }

    /** @param array<string, mixed> $params @param array<string, string> $headers @return array<string, mixed> */
    private function post(string $path, array $params = [], array $headers = []): array
    {
        return $this->request('post', $path, $params, $headers);
    }

    /** @param array<string, mixed> $params @param array<string, string> $headers @return array<string, mixed> */
    private function request(string $method, string $path, array $params = [], array $headers = []): array
    {
        $pending = Http::withToken($this->secretKey())->acceptJson()->asForm()->timeout(20);
        foreach ($headers as $name => $value) {
            $pending = $pending->withHeaders([$name => $value]);
        }
        $response = $method === 'get'
            ? $pending->get($this->apiBase().$path, $params)
            : $pending->{$method}($this->apiBase().$path, $params);

        if (! $response->successful()) {
            $message = (string) data_get($response->json(), 'error.message', 'HTTP '.$response->status());
            throw new RuntimeException('Stripe API error: '.$message);
        }

        $body = $response->json();

        return is_array($body) ? $body : [];
    }
}
