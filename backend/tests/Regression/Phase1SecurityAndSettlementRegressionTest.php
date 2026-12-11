<?php

declare(strict_types=1);

namespace Tests\Regression;

use App\Models\Event;
use App\Models\MenuItem;
use App\Models\NotificationLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\Payout;
use App\Models\PickupWindow;
use App\Models\Settlement;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Payments\StripeConnectService;
use App\Services\PayoutService;
use App\Services\RefundRequestService;
use App\Services\SettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class Phase1SecurityAndSettlementRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private Event $event;

    private User $host;

    private User $victim;

    private User $attacker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizer = Organizer::create(['name' => 'Phase1 Org', 'slug' => 'phase1-org']);
        $this->event = Event::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'slug' => 'phase1-gala',
            'title' => 'Phase 1 Gala',
            'date_str' => 'Saturday, December 12, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'event_date_iso' => now()->addDays(14)->toDateString(),
            'start_time' => '18:00',
            'starts_at' => now()->addDays(14)->setTime(18, 0),
            'timezone' => 'America/New_York',
            'currency' => 'USD',
            'venue_name' => 'Harbor Hall',
            'venue_address' => 'Miami, FL',
            'organizer_name' => 'Phase1 Org',
            'organizer_phone' => '+13055550000',
            'advance_order_deadline' => now()->addDays(10),
            'food_order_modification_deadline_hours' => 24,
            'supports_food_ordering' => true,
            'status' => 'published',
            'visibility' => 'public',
            'is_ordering_open' => true,
        ]);

        $this->host = User::create([
            'name' => 'Event Host',
            'email' => 'host-p1@example.test',
            'password' => bcrypt('password'),
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
        UserRole::create(['user_id' => $this->host->id, 'role' => 'event_host', 'is_active' => true, 'assigned_at' => now()]);
        OrganizerUser::create(['organizer_id' => $this->organizer->id, 'user_id' => $this->host->id, 'role' => 'event_owner', 'is_active' => true]);

        $this->victim = User::create([
            'name' => 'Victim Buyer',
            'email' => 'victim@example.test',
            'phone' => '+13055550199',
            'password' => bcrypt('password'),
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
        UserRole::create(['user_id' => $this->victim->id, 'role' => 'attendee', 'is_active' => true, 'assigned_at' => now()]);

        $this->attacker = User::create([
            'name' => 'Attacker User',
            'email' => 'attacker@example.test',
            'phone' => '+13055550999',
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);
        UserRole::create(['user_id' => $this->attacker->id, 'role' => 'attendee', 'is_active' => true, 'assigned_at' => now()]);
    }

    public function test_unverified_phone_match_cannot_hijack_another_users_order_or_notifications(): void
    {
        $victimOrder = Order::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'event_id' => $this->event->id,
            'user_id' => $this->victim->id,
            'ticket_code' => 'VICTIM01',
            'order_number' => 'ORD-VICTIM-01',
            'customer_name' => $this->victim->name,
            'customer_phone' => '+1 (305) 555-0199',
            'email' => $this->victim->email,
            'method' => 'card',
            'subtotal_minor' => 2500,
            'total_minor' => 2500,
            'amount_paid_minor' => 2500,
            'currency' => 'USD',
            'status' => 'paid',
            'fulfillment_status' => 'unprepared',
            'secure_ticket_token' => 'tok_victim_secret_token_123456',
            'verified_at' => now(),
        ]);

        NotificationLog::create([
            'idempotency_key' => 'sms-victim-01',
            'order_id' => null,
            'customer_name' => $this->victim->name,
            'recipient' => '13055550199',
            'channel' => 'sms',
            'trigger' => 'ticket_issued',
            'title' => 'Your ticket',
            'message' => 'Private SMS code VICTIM01',
            'status' => 'sent',
            'organizer_id' => $this->organizer->id,
        ]);

        // Attacker sets their profile phone to the victim's phone number.
        $this->actingAs($this->attacker)
            ->putJson(route('api.profile.update'), ['phone' => '+13055550199'])
            ->assertOk();

        $this->assertNull($this->attacker->fresh()->phone_verified_at);

        // Attacker is blocked across ticket view, QR reissue, status API, refund request, dashboard, and notifications.
        $this->actingAs($this->attacker)->get(route('tickets.show', $victimOrder))->assertNotFound();
        $this->actingAs($this->attacker)->post(route('tickets.reissue', $victimOrder))->assertNotFound();
        $this->actingAs($this->attacker)->getJson(route('api.orders.status', $victimOrder))->assertNotFound();
        $this->actingAs($this->attacker)->get(route('tickets.refund-request', $victimOrder))->assertNotFound();
        $this->actingAs($this->attacker)->postJson(route('attendee.retrieve-ticket'), [
            'order_number' => $victimOrder->order_number,
            'ticket_code' => $victimOrder->ticket_code,
        ])->assertForbidden();

        $dashboard = $this->actingAs($this->attacker)->getJson(route('attendee.dashboard'))->assertOk();
        $this->assertSame(0, $dashboard->json('total_orders_count'));

        $notifications = $this->actingAs($this->attacker)->getJson(route('api.notifications.index'))->assertOk();
        $this->assertCount(0, $notifications->json('data'));

        // Victim retains full access and their original QR token was never rotated.
        $this->assertSame('tok_victim_secret_token_123456', $victimOrder->fresh()->secure_ticket_token);
        $this->actingAs($this->victim)->get(route('tickets.show', $victimOrder))->assertOk();
    }

    public function test_modifying_someone_elses_order_is_a_404_before_the_form_is_validated(): void
    {
        $order = Order::allTenants()->create([
            'organizer_id' => $this->organizer->id, 'event_id' => $this->event->id, 'user_id' => $this->victim->id,
            'ticket_code' => 'VICTIM02', 'order_number' => 'ORD-VICTIM-02', 'customer_name' => $this->victim->name,
            'customer_phone' => '+1 (305) 555-0199', 'email' => $this->victim->email, 'method' => 'card',
            'subtotal_minor' => 2500, 'total_minor' => 2500, 'amount_paid_minor' => 0, 'currency' => 'USD',
            'status' => 'pending', 'fulfillment_status' => 'unprepared', 'secure_ticket_token' => 'tok_victim_secret_token_654321',
        ]);
        $invalid = ['items' => [['quantity' => 'lots']], 'reason' => str_repeat('x', 400)];

        // A stranger learns nothing about the form: the same 404 as an unknown order, never 422 field errors.
        $this->actingAs($this->attacker)->patchJson("/api/v1/orders/{$order->id}", $invalid)
            ->assertNotFound()->assertExactJson(['error' => 'Order not found.']);
        $this->actingAs($this->attacker)->patchJson('/api/v1/orders/'.Str::uuid(), $invalid)
            ->assertNotFound()->assertExactJson(['error' => 'Order not found.']);
        // The owner gets the validation errors.
        $this->actingAs($this->victim)->patchJson("/api/v1/orders/{$order->id}", $invalid)
            ->assertUnprocessable()->assertJsonValidationErrors(['items.0.quantity', 'reason']);
    }

    public function test_paid_order_cannot_increase_balance_owed_and_underpaid_order_blocks_handover(): void
    {
        $dish = MenuItem::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'event_id' => $this->event->id,
            'name' => 'Jerk Chicken',
            'category' => 'Mains',
            'pricing_type' => 'fixed',
            'price_usd' => 15,
            'price_minor' => 1500,
            'currency' => 'USD',
            'available_stock' => 20,
            'is_active' => true,
        ]);

        PickupWindow::create([
            'organizer_id' => $this->organizer->id,
            'event_id' => $this->event->id,
            'key' => '19:00-20:00',
            'start_time' => '19:00',
            'end_time' => '20:00',
            'max_orders' => 25,
            'is_active' => true,
        ]);

        $order = Order::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'event_id' => $this->event->id,
            'user_id' => $this->victim->id,
            'ticket_code' => 'PAIDMOD1',
            'order_number' => 'ORD-PAIDMOD-1',
            'customer_name' => $this->victim->name,
            'customer_phone' => $this->victim->phone,
            'email' => $this->victim->email,
            'method' => 'card',
            'subtotal_minor' => 1500,
            'total_minor' => 1500,
            'amount_paid_minor' => 1500,
            'currency' => 'USD',
            'status' => 'paid',
            'fulfillment_status' => 'unprepared',
            'pickup_window' => '19:00-20:00',
            'secure_ticket_token' => 'tok_paidmod_1',
            'verified_at' => now(),
        ]);

        $line = OrderItem::create([
            'order_id' => $order->id,
            'menu_item_id' => $dish->id,
            'line_type' => OrderItem::ITEM,
            'name' => $dish->name,
            'category' => 'Mains',
            'pricing_type' => 'fixed',
            'unit_price_minor' => 1500,
            'line_total_minor' => 1500,
            'base_price' => 15,
            'final_item_price' => 15,
            'currency' => 'USD',
            'quantity' => 1,
            'collected_quantity' => 0,
        ]);

        // Attempt to add unpaid portions to an already-paid order is rejected and rolls back stock.
        $this->actingAs($this->victim)
            ->patchJson("/api/v1/orders/{$order->id}", [
                'items' => [
                    ['order_item_id' => $line->id, 'quantity' => 4],
                ],
            ])
            ->assertStatus(422);

        $order->refresh();
        $this->assertSame(1500, (int) $order->total_minor);
        $this->assertSame(1, (int) $line->fresh()->quantity);
        $this->assertSame(20, (int) $dish->fresh()->available_stock);

        // Non-monetary dietary flag change on a paid order remains allowed.
        $this->actingAs($this->victim)
            ->patchJson("/api/v1/orders/{$order->id}", [
                'dietary_requirements' => ['gluten_free'],
            ])
            ->assertOk();
        $this->assertSame(['gluten_free'], $order->fresh()->dietary_requirements);

        // Even if an order row has status='paid' with amount_paid_minor < total_minor, handover refuses without supervisor override.
        $this->assertTrue($order->fresh()->isEligibleForHandover());
        $order->forceFill(['total_minor' => 3000, 'amount_paid_minor' => 1500])->save();
        $this->assertFalse($order->fresh()->isEligibleForHandover());

        $this->actingAs($this->host)
            ->postJson("/api/v1/operations/orders/{$order->id}/items/{$line->id}/handover", ['quantity_delta' => 1])
            ->assertStatus(422);
    }

    public function test_stripe_connect_sets_application_fee_reverses_transfer_and_cancels_or_adjusts_settlement(): void
    {
        config([
            'payments.stripe.secret_key' => 'sk_test_phase1',
            'payments.stripe.publishable_key' => 'pk_test_phase1',
            'payments.stripe.webhook_secret' => 'whsec_phase1',
            'payments.stripe.api_base' => 'https://stripe.test',
            'payments.settlement.platform_fee_bp' => 500, // 5%
            'payments.settlement.payout_delay_days' => 0,
        ]);

        $this->organizer->forceFill([
            'stripe_account_id' => 'acct_connected_123',
            'stripe_connect_status' => 'enabled',
        ])->save();

        $order = Order::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'event_id' => $this->event->id,
            'user_id' => $this->victim->id,
            'ticket_code' => 'STRIPE01',
            'order_number' => 'ORD-STRIPE-01',
            'customer_name' => $this->victim->name,
            'customer_phone' => $this->victim->phone,
            'email' => $this->victim->email,
            'method' => 'card',
            'subtotal_minor' => 10000,
            'total_minor' => 10000,
            'amount_paid_minor' => 0,
            'refunded_minor' => 0,
            'currency' => 'USD',
            'status' => 'awaiting_payment',
            'secure_ticket_token' => 'tok_stripe_01',
        ]);

        $capturedIntentBody = [];
        $capturedRefundBody = [];

        Http::fake([
            'https://stripe.test/v1/payment_intents' => function (HttpClientRequest $req) use (&$capturedIntentBody) {
                $capturedIntentBody = $req->data();

                return Http::response([
                    'id' => 'pi_connect_100',
                    'client_secret' => 'pi_connect_100_secret_abc',
                ], 200);
            },
            'https://stripe.test/v1/refunds' => function (HttpClientRequest $req) use (&$capturedRefundBody) {
                $capturedRefundBody = $req->data();

                return Http::response([
                    'id' => 're_connect_100',
                    'status' => 'succeeded',
                ], 200);
            },
        ]);

        $stripe = app(StripeConnectService::class);
        $created = $stripe->createPaymentIntent($order);

        $this->assertSame('acct_connected_123', $capturedIntentBody['transfer_data']['destination'] ?? null);
        $this->assertSame(500, (int) ($capturedIntentBody['application_fee_amount'] ?? 0));

        // Simulate payment_intent.succeeded webhook → records Settlement.
        $applied = $stripe->handleWebhookEvent([
            'id' => 'evt_pi_succeeded_100',
            'type' => 'payment_intent.succeeded',
            'data' => [
                'object' => [
                    'id' => 'pi_connect_100',
                    'amount' => 10000,
                    'amount_received' => 10000,
                    'currency' => 'usd',
                    'latest_charge' => ['id' => 'ch_connect_100'],
                    'metadata' => ['eventbite_order_id' => (string) $order->id],
                ],
            ],
        ]);
        $this->assertSame('applied', $applied);

        $payment = $created['payment']->fresh();
        $settlement = Settlement::withoutGlobalScopes()->where('payment_id', $payment->id)->sole();
        $this->assertSame(Settlement::PENDING, $settlement->status);
        $this->assertSame(10000, (int) $settlement->gross_amount_minor);

        // Partial refund ($40 of $100) reverses transfer proportionally and shrinks unsettled balance to $60.
        $partialReq = app(RefundRequestService::class)->request($this->victim, $order->fresh(), 4000, 'Friend could not make it.');
        app(RefundRequestService::class)->review($this->host, $partialReq, 'approved', 'Approved partial refund', 4000);

        $this->assertSame('true', $capturedRefundBody['reverse_transfer'] ?? null);
        $this->assertSame('true', $capturedRefundBody['refund_application_fee'] ?? null);
        $this->assertSame(6000, (int) $settlement->fresh()->gross_amount_minor);
        $this->assertSame(Settlement::PENDING, $settlement->fresh()->status);

        // Remaining refund ($60) cancels the settlement completely so PayoutService never pays out a refunded order.
        $fullReq = app(RefundRequestService::class)->request($this->victim, $order->fresh(), 6000, 'Cannot attend at all now.');
        app(RefundRequestService::class)->review($this->host, $fullReq, 'approved', 'Approved remaining refund', 6000);

        $this->assertSame(Settlement::CANCELLED, $settlement->fresh()->status);
        app(SettlementService::class)->releaseEligible();
        $payoutRun = app(PayoutService::class)->generateDue();
        $this->assertSame(0, $payoutRun['created']);
        $this->assertSame(0, Payout::withoutGlobalScopes()->count());
    }
}
