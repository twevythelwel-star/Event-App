<?php

declare(strict_types=1);

namespace Tests\Payment;

use App\Models\Event;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\Payment;
use App\Models\PaymentWebhookEvent;
use App\Models\Payout;
use App\Models\Settlement;
use App\Services\Payments\StripeConnectService;
use App\Services\PayoutService;
use App\Services\SettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What each Stripe event does once its signature is verified, and what the endpoint refuses.
 * Stripe itself is never called: every event is a payload shaped like the one Stripe sends.
 */
class StripeWebhookEventsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_events_test';

    private Organizer $organizer;

    private Order $order;

    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        config()->set('payments.stripe.webhook_secret', self::SECRET);

        $this->organizer = Organizer::create(['name' => 'Webhook Org', 'slug' => 'webhook-org']);
        $event = Event::allTenants()->create([
            'organizer_id' => $this->organizer->id, 'slug' => 'webhook-event', 'title' => 'Webhook Event',
            'date_str' => 'Saturday', 'time_str' => '6 PM', 'venue_name' => 'Hall', 'venue_address' => 'Main Street',
            'organizer_name' => 'Webhook Org', 'organizer_phone' => '+12025550123', 'currency' => 'USD',
            'advance_order_deadline' => now()->addWeek(), 'status' => 'published', 'is_ordering_open' => true,
        ]);
        $this->order = Order::allTenants()->create([
            'organizer_id' => $this->organizer->id, 'event_id' => $event->id,
            'ticket_code' => 'WHK-100', 'order_number' => 'ORD-WHK-100', 'customer_name' => 'Test Guest',
            'customer_phone' => '+12025550123', 'method' => 'card', 'subtotal' => 10, 'total_amount' => 10,
            'amount_paid' => 0, 'subtotal_minor' => 1000, 'total_minor' => 1000, 'amount_paid_minor' => 0,
            'currency' => 'USD', 'status' => 'awaiting_payment', 'secure_ticket_token' => 'tok_webhook-test-100',
        ]);
        $this->payment = Payment::create([
            'order_id' => $this->order->id, 'organizer_id' => $this->organizer->id, 'provider' => 'stripe',
            'method' => 'card', 'status' => Payment::PROCESSING, 'amount_minor' => 1000, 'currency' => 'USD',
            'amount_received_minor' => 0, 'provider_reference' => 'pi_whk', 'idempotency_key' => 'idem_whk',
        ]);
    }

    /**
     * @param  array<string, mixed>  $object
     * @return array<string, mixed>
     */
    private function stripeEvent(string $type, array $object, string $id = 'evt_whk_1'): array
    {
        return ['id' => $id, 'type' => $type, 'data' => ['object' => $object]];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function intent(array $overrides = []): array
    {
        return array_replace([
            'id' => 'pi_whk', 'amount' => 1000, 'amount_received' => 1000, 'currency' => 'usd',
            'metadata' => ['eventbite_order_id' => $this->order->id],
            'latest_charge' => ['id' => 'ch_whk'],
        ], $overrides);
    }

    /** @param  array<string, mixed>  $event */
    private function handle(array $event): string
    {
        return app(StripeConnectService::class)->handleWebhookEvent($event);
    }

    /** @param  array<string, mixed>  $event */
    private function deliver(array $event, ?string $signatureHeader = null, ?string $rawBody = null): TestResponse
    {
        $payload = $rawBody ?? (string) json_encode($event);
        $timestamp = time();
        $header = $signatureHeader
            ?? 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, self::SECRET);

        return $this->call('POST', '/api/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $header,
        ], $payload);
    }

    private function settledPayment(): Settlement
    {
        $this->payment->forceFill([
            'status' => Payment::SUCCEEDED, 'amount_received_minor' => 1000,
            'provider_capture_id' => 'ch_whk', 'succeeded_at' => now(),
        ])->save();
        $this->order->forceFill(['status' => 'paid', 'amount_paid_minor' => 1000])->save();

        return app(SettlementService::class)->recordForPayment($this->payment->fresh());
    }

    // ------------------------------------------------------------------
    // payment_intent.succeeded
    // ------------------------------------------------------------------

    public function test_a_succeeded_intent_marks_the_order_paid_and_records_a_settlement(): void
    {
        $this->assertSame('applied', $this->handle($this->stripeEvent('payment_intent.succeeded', $this->intent())));

        $payment = $this->payment->fresh();
        $this->assertSame(Payment::SUCCEEDED, $payment->status);
        $this->assertSame(1000, (int) $payment->amount_received_minor);
        $this->assertSame('ch_whk', $payment->provider_capture_id);
        $this->assertNotNull($payment->succeeded_at);

        $order = $this->order->fresh();
        $this->assertSame('paid', $order->status);
        $this->assertSame(1000, (int) $order->amount_paid_minor);
        $this->assertSame('stripe_webhook', $order->verified_by);
        $this->assertNotNull($order->verified_at);

        $settlement = Settlement::withoutGlobalScopes()->where('payment_id', $payment->id)->first();
        $this->assertNotNull($settlement);
        $this->assertSame(1000, (int) $settlement->gross_amount_minor);
        $this->assertSame('applied', PaymentWebhookEvent::query()->firstOrFail()->result);
    }

    public function test_a_payment_covering_part_of_the_order_leaves_it_partially_paid(): void
    {
        $this->payment->forceFill(['amount_minor' => 600])->save();

        $this->handle($this->stripeEvent('payment_intent.succeeded', $this->intent(['amount' => 600, 'amount_received' => 600])));

        $order = $this->order->fresh();
        $this->assertSame('partially_paid', $order->status);
        $this->assertSame(600, (int) $order->amount_paid_minor);
        $this->assertNull($order->verified_at);
    }

    public function test_an_intent_for_a_different_amount_is_refused(): void
    {
        $this->assertSame('ignored', $this->handle($this->stripeEvent('payment_intent.succeeded', $this->intent(['amount' => 100, 'amount_received' => 100]))));

        $this->assertSame(Payment::PROCESSING, $this->payment->fresh()->status);
        $this->assertSame('awaiting_payment', $this->order->fresh()->status);
        $this->assertSame(0, Settlement::withoutGlobalScopes()->count());
    }

    public function test_an_intent_in_a_different_currency_is_refused(): void
    {
        $this->assertSame('ignored', $this->handle($this->stripeEvent('payment_intent.succeeded', $this->intent(['currency' => 'eur']))));

        $this->assertSame(Payment::PROCESSING, $this->payment->fresh()->status);
        $this->assertSame('awaiting_payment', $this->order->fresh()->status);
    }

    public function test_an_intent_naming_another_order_is_refused(): void
    {
        $intent = $this->intent(['metadata' => ['eventbite_order_id' => 'some-other-order']]);

        $this->assertSame('ignored', $this->handle($this->stripeEvent('payment_intent.succeeded', $intent)));

        $this->assertSame(Payment::PROCESSING, $this->payment->fresh()->status);
        $this->assertSame('awaiting_payment', $this->order->fresh()->status);
    }

    public function test_an_intent_for_an_unknown_payment_is_ignored(): void
    {
        $this->assertSame('ignored', $this->handle($this->stripeEvent('payment_intent.succeeded', $this->intent(['id' => 'pi_unknown']))));

        $this->assertSame(Payment::PROCESSING, $this->payment->fresh()->status);
        $this->assertSame('awaiting_payment', $this->order->fresh()->status);
    }

    // ------------------------------------------------------------------
    // payment_intent.payment_failed / payment_intent.canceled
    // ------------------------------------------------------------------

    public function test_a_failed_intent_records_why_and_leaves_the_order_open_for_another_try(): void
    {
        $intent = $this->intent(['last_payment_error' => ['code' => 'card_declined', 'message' => 'Your card was declined.']]);

        $this->assertSame('applied', $this->handle($this->stripeEvent('payment_intent.payment_failed', $intent)));

        $payment = $this->payment->fresh();
        $this->assertSame(Payment::FAILED, $payment->status);
        $this->assertSame('card_declined', $payment->failure_code);
        $this->assertSame('Your card was declined.', $payment->failure_message);
        $this->assertSame('awaiting_payment', $this->order->fresh()->status);
    }

    public function test_a_late_failure_never_undoes_a_succeeded_payment(): void
    {
        $this->handle($this->stripeEvent('payment_intent.succeeded', $this->intent(), 'evt_whk_ok'));

        $this->assertSame('applied', $this->handle($this->stripeEvent('payment_intent.canceled', $this->intent(), 'evt_whk_late')));

        $this->assertSame(Payment::SUCCEEDED, $this->payment->fresh()->status);
        $this->assertSame('paid', $this->order->fresh()->status);
    }

    // ------------------------------------------------------------------
    // charge.refunded
    // ------------------------------------------------------------------

    public function test_a_full_refund_cancels_the_settlement(): void
    {
        $settlement = $this->settledPayment();

        $charge = ['id' => 'ch_whk', 'payment_intent' => 'pi_whk', 'amount_refunded' => 1000];
        $this->assertSame('applied', $this->handle($this->stripeEvent('charge.refunded', $charge)));

        $this->assertSame(Settlement::CANCELLED, $settlement->fresh()->status);
    }

    public function test_a_partial_refund_reduces_the_settlement_to_what_was_kept(): void
    {
        $settlement = $this->settledPayment();

        $charge = ['id' => 'ch_whk', 'payment_intent' => 'pi_whk', 'amount_refunded' => 400];
        $this->assertSame('applied', $this->handle($this->stripeEvent('charge.refunded', $charge)));

        $settlement = $settlement->fresh();
        $this->assertSame(Settlement::PENDING, $settlement->status);
        $this->assertSame(600, (int) $settlement->gross_amount_minor);
        $this->assertSame(600 - (int) $settlement->fees_minor, (int) $settlement->net_amount_minor);
    }

    public function test_a_refund_without_a_payment_intent_is_matched_by_its_charge(): void
    {
        $settlement = $this->settledPayment();

        $this->handle($this->stripeEvent('charge.refunded', ['id' => 'ch_whk', 'amount_refunded' => 1000]));

        $this->assertSame(Settlement::CANCELLED, $settlement->fresh()->status);
    }

    public function test_a_refund_of_nothing_is_ignored(): void
    {
        $settlement = $this->settledPayment();

        $charge = ['id' => 'ch_whk', 'payment_intent' => 'pi_whk', 'amount_refunded' => 0];
        $this->assertSame('ignored', $this->handle($this->stripeEvent('charge.refunded', $charge)));

        $this->assertSame(Settlement::PENDING, $settlement->fresh()->status);
        $this->assertSame(1000, (int) $settlement->fresh()->gross_amount_minor);
    }

    // ------------------------------------------------------------------
    // payout.paid / payout.failed
    // ------------------------------------------------------------------

    private function scheduledPayout(): Payout
    {
        config(['payments.settlement.payout_delay_days' => 0]);
        $this->settledPayment();
        app(SettlementService::class)->releaseEligible();
        app(PayoutService::class)->generateDue();

        return Payout::withoutGlobalScopes()->firstOrFail();
    }

    public function test_a_paid_payout_completes_the_payout_and_its_settlements(): void
    {
        $payout = $this->scheduledPayout();

        $event = $this->stripeEvent('payout.paid', ['id' => 'po_whk', 'metadata' => ['eventbite_payout_id' => $payout->id]]);
        $this->assertSame('applied', $this->handle($event));

        $payout = $payout->fresh();
        $this->assertSame(Payout::COMPLETED, $payout->status);
        $this->assertSame('po_whk', $payout->provider_reference);
        $this->assertSame(Settlement::COMPLETED, Settlement::withoutGlobalScopes()->firstOrFail()->status);
    }

    public function test_a_payout_is_found_by_its_stripe_reference_when_metadata_is_missing(): void
    {
        $payout = $this->scheduledPayout();
        $payout->forceFill(['provider_reference' => 'po_whk_ref'])->save();

        $this->handle($this->stripeEvent('payout.paid', ['id' => 'po_whk_ref']));

        $this->assertSame(Payout::COMPLETED, $payout->fresh()->status);
    }

    public function test_a_failed_payout_records_the_reason_and_keeps_the_money_for_the_next_run(): void
    {
        $payout = $this->scheduledPayout();

        $event = $this->stripeEvent('payout.failed', [
            'id' => 'po_whk', 'failure_message' => 'The bank account has been closed.',
            'metadata' => ['eventbite_payout_id' => $payout->id],
        ]);
        $this->assertSame('applied', $this->handle($event));

        $payout = $payout->fresh();
        $this->assertSame(Payout::FAILED, $payout->status);
        $this->assertSame('The bank account has been closed.', $payout->failure_reason);
        $this->assertSame(Settlement::PROCESSING, Settlement::withoutGlobalScopes()->firstOrFail()->status);
    }

    public function test_a_payout_event_for_an_unknown_payout_is_ignored(): void
    {
        $this->assertSame('ignored', $this->handle($this->stripeEvent('payout.paid', ['id' => 'po_unknown'])));
    }

    // ------------------------------------------------------------------
    // account.updated
    // ------------------------------------------------------------------

    /** @return array<string, array{array<string, bool>, string}> */
    public static function accountStates(): array
    {
        return [
            'charges and payouts on' => [['charges_enabled' => true, 'payouts_enabled' => true, 'details_submitted' => true], 'enabled'],
            'details in, payouts off' => [['charges_enabled' => true, 'payouts_enabled' => false, 'details_submitted' => true], 'restricted'],
            'still onboarding' => [['charges_enabled' => false, 'payouts_enabled' => false, 'details_submitted' => false], 'onboarding'],
        ];
    }

    /**
     * @param  array<string, bool>  $flags
     */
    #[DataProvider('accountStates')]
    public function test_an_account_update_sets_the_organizers_connect_status(array $flags, string $expectedStatus): void
    {
        $this->organizer->forceFill(['stripe_account_id' => 'acct_whk'])->save();

        $this->assertSame('applied', $this->handle($this->stripeEvent('account.updated', ['id' => 'acct_whk'] + $flags)));

        $this->assertSame($expectedStatus, $this->organizer->fresh()->stripe_connect_status);
    }

    public function test_an_account_update_for_an_unknown_account_is_ignored(): void
    {
        $this->assertSame('ignored', $this->handle($this->stripeEvent('account.updated', ['id' => 'acct_unknown', 'charges_enabled' => true])));
    }

    // ------------------------------------------------------------------
    // The endpoint
    // ------------------------------------------------------------------

    public function test_a_signed_delivery_is_applied_through_the_endpoint(): void
    {
        $this->deliver($this->stripeEvent('payment_intent.succeeded', $this->intent()))
            ->assertOk()
            ->assertJson(['received' => true, 'result' => 'applied']);

        $this->assertSame('paid', $this->order->fresh()->status);
    }

    public function test_a_delivery_signed_with_an_old_and_a_new_secret_is_accepted(): void
    {
        $payload = (string) json_encode($this->stripeEvent('payment_intent.succeeded', $this->intent()));
        $timestamp = time();
        $valid = hash_hmac('sha256', $timestamp.'.'.$payload, self::SECRET);

        $this->deliver([], 't='.$timestamp.',v1=0000,v1='.$valid, $payload)->assertOk();

        $this->assertSame('paid', $this->order->fresh()->status);
    }

    /** @return array<string, array{string}> */
    public static function badSignatures(): array
    {
        return [
            'wrong signature' => ['t={now},v1=deadbeef'],
            'no timestamp' => ['v1={valid}'],
            'no v1 signature' => ['t={now}'],
            'signed too long ago' => ['t={old},v1={old_valid}'],
        ];
    }

    #[DataProvider('badSignatures')]
    public function test_a_badly_signed_delivery_is_refused_and_changes_nothing(string $headerTemplate): void
    {
        $payload = (string) json_encode($this->stripeEvent('payment_intent.succeeded', $this->intent()));
        $now = time();
        $old = $now - 3600;
        $header = strtr($headerTemplate, [
            '{now}' => (string) $now,
            '{old}' => (string) $old,
            '{valid}' => hash_hmac('sha256', $now.'.'.$payload, self::SECRET),
            '{old_valid}' => hash_hmac('sha256', $old.'.'.$payload, self::SECRET),
        ]);

        $this->deliver([], $header, $payload)->assertStatus(400);

        $this->assertSame('awaiting_payment', $this->order->fresh()->status);
        $this->assertSame(0, PaymentWebhookEvent::count());
    }

    public function test_every_delivery_is_refused_when_no_secret_is_configured(): void
    {
        config()->set('payments.stripe.webhook_secret', '');

        $this->deliver($this->stripeEvent('payment_intent.succeeded', $this->intent()))->assertStatus(400);

        $this->assertSame('awaiting_payment', $this->order->fresh()->status);
    }

    public function test_a_signed_body_that_is_not_json_is_refused(): void
    {
        $this->deliver([], null, 'not json')->assertStatus(400);

        $this->assertSame(0, PaymentWebhookEvent::count());
    }

    public function test_an_event_that_fails_to_apply_answers_500_so_stripe_retries(): void
    {
        $payout = $this->scheduledPayout();
        $payout->forceFill(['status' => Payout::CANCELLED])->save();

        $this->deliver($this->stripeEvent('payout.paid', ['id' => 'po_whk', 'metadata' => ['eventbite_payout_id' => $payout->id]]))
            ->assertStatus(500);

        $record = PaymentWebhookEvent::query()->firstOrFail();
        $this->assertSame('failed', $record->result);
        $this->assertNotNull($record->note);
    }
}
