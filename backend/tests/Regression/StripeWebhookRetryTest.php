<?php

declare(strict_types=1);

namespace Tests\Regression;

use App\Models\Event;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\Payment;
use App\Models\PaymentWebhookEvent;
use App\Services\Payments\StripeConnectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Guards the 2026-12-07 regrade finding: a Stripe event whose first delivery failed was recorded as
 * failed, and every redelivery Stripe sent afterwards was answered "duplicate" without being applied.
 */
class StripeWebhookRetryTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $organizer = Organizer::create(['name' => 'Retry Org', 'slug' => 'retry-org']);
        $event = Event::allTenants()->create([
            'organizer_id' => $organizer->id, 'slug' => 'retry-event', 'title' => 'Retry Event',
            'date_str' => 'Saturday', 'time_str' => '6 PM', 'venue_name' => 'Hall', 'venue_address' => 'Main Street',
            'organizer_name' => 'Retry Org', 'organizer_phone' => '+12025550123', 'currency' => 'USD',
            'advance_order_deadline' => now()->addWeek(), 'status' => 'published', 'is_ordering_open' => true,
        ]);
        $this->order = Order::allTenants()->create([
            'organizer_id' => $organizer->id, 'event_id' => $event->id,
            'ticket_code' => 'RTY-100', 'order_number' => 'ORD-RTY-100', 'customer_name' => 'Test Guest',
            'customer_phone' => '+12025550123', 'method' => 'card', 'subtotal' => 10, 'total_amount' => 10,
            'amount_paid' => 0, 'subtotal_minor' => 1000, 'total_minor' => 1000, 'amount_paid_minor' => 0,
            'currency' => 'USD', 'status' => 'awaiting_payment', 'secure_ticket_token' => 'tok_retry-test-100',
        ]);
        Payment::create([
            'order_id' => $this->order->id, 'organizer_id' => $organizer->id, 'provider' => 'stripe', 'method' => 'card',
            'status' => Payment::PROCESSING, 'amount_minor' => 1000, 'currency' => 'USD', 'amount_received_minor' => 0,
            'provider_reference' => 'pi_retry', 'idempotency_key' => 'idem_retry',
        ]);
    }

    /** @return array<string, mixed> */
    private function succeededEvent(): array
    {
        return [
            'id' => 'evt_retry_1',
            'type' => 'payment_intent.succeeded',
            'data' => ['object' => [
                'id' => 'pi_retry', 'amount' => 1000, 'amount_received' => 1000, 'currency' => 'usd',
                'metadata' => ['eventbite_order_id' => $this->order->id],
                'latest_charge' => ['id' => 'ch_retry'],
            ]],
        ];
    }

    private function recordDelivery(string $result): PaymentWebhookEvent
    {
        return PaymentWebhookEvent::create([
            'provider' => 'stripe', 'event_id' => 'evt_retry_1', 'type' => 'payment_intent.succeeded',
            'payload_sha256' => hash('sha256', 'earlier delivery'), 'result' => $result,
        ]);
    }

    public function test_a_redelivered_event_whose_first_attempt_failed_is_applied(): void
    {
        $this->recordDelivery('failed');

        $result = app(StripeConnectService::class)->handleWebhookEvent($this->succeededEvent());

        $this->assertSame('applied', $result);
        $this->assertSame('paid', $this->order->fresh()->status);
        $this->assertSame(Payment::SUCCEEDED, Payment::query()->firstOrFail()->status);
        $this->assertSame('applied', PaymentWebhookEvent::query()->firstOrFail()->result);
        $this->assertSame(1, PaymentWebhookEvent::count());
    }

    public function test_an_applied_event_is_still_answered_as_a_duplicate(): void
    {
        $service = app(StripeConnectService::class);

        $this->assertSame('applied', $service->handleWebhookEvent($this->succeededEvent()));
        $this->assertSame('duplicate', $service->handleWebhookEvent($this->succeededEvent()));
        $this->assertSame('applied', PaymentWebhookEvent::query()->firstOrFail()->result);
    }

    public function test_an_event_another_worker_is_processing_is_not_applied_twice(): void
    {
        $this->recordDelivery('received');

        $result = app(StripeConnectService::class)->handleWebhookEvent($this->succeededEvent());

        $this->assertSame('duplicate', $result);
        $this->assertSame('awaiting_payment', $this->order->fresh()->status);
    }

    public function test_an_event_left_unfinished_by_a_crashed_worker_is_applied_after_the_stale_window(): void
    {
        $delivery = $this->recordDelivery('received');
        $delivery->forceFill(['updated_at' => now()->subMinutes(StripeConnectService::WEBHOOK_STALE_MINUTES + 1)])
            ->saveQuietly();

        $result = app(StripeConnectService::class)->handleWebhookEvent($this->succeededEvent());

        $this->assertSame('applied', $result);
        $this->assertSame('paid', $this->order->fresh()->status);
    }

    public function test_the_endpoint_answers_a_redelivery_of_a_failed_event_with_success(): void
    {
        config()->set('payments.stripe.webhook_secret', 'whsec_test');
        $this->recordDelivery('failed');
        $payload = (string) json_encode($this->succeededEvent());
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_test');

        $this->call('POST', '/api/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature,
        ], $payload)->assertOk()->assertJson(['result' => 'applied']);

        $this->assertSame('paid', $this->order->fresh()->status);
    }
}
