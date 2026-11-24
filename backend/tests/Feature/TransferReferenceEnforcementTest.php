<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\HostPaymentPolicy;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\User;
use App\Services\OrderPlacementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The organizer's saved payment policy (require_transfer_reference /
 * require_sender_name) must be enforced at order placement for every
 * entry point, since they all funnel through OrderPlacementService.
 */
class TransferReferenceEnforcementTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private Event $event;

    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizer = Organizer::create(['name' => 'Ref Org', 'slug' => 'ref-org']);
        $this->event = Event::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'slug' => 'ref-night',
            'title' => 'Ref Night',
            'date_str' => 'Saturday, December 12, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'currency' => 'JMD',
            'venue_name' => 'Montego Bay Pier',
            'venue_address' => 'Montego Bay',
            'organizer_name' => 'Ref Org',
            'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
            'is_ordering_open' => true,
            'packaging_fee_jmd' => 0,
            'ticket_tiers' => [
                ['id' => 'tier-ga', 'name' => 'General Admission', 'price_jmd' => 2000, 'quantity_available' => 50, 'max_per_order' => 4],
            ],
        ]);
        MenuItem::allTenants()->create([
            'organizer_id' => $this->organizer->id, 'event_id' => $this->event->id, 'name' => 'Escovitch Fish',
            'category' => 'Mains', 'pricing_type' => 'fixed', 'price_usd' => 10, 'price_jmd' => 1500,
            'available_stock' => 10, 'is_active' => true,
        ]);
        $this->buyer = User::create(['name' => 'Ref Buyer', 'email' => 'ref@example.test', 'phone' => '+18765550123', 'password' => bcrypt('password'), 'status' => 'active']);
    }

    private function policy(array $attributes = []): HostPaymentPolicy
    {
        return HostPaymentPolicy::create(array_merge([
            'organizer_id' => $this->organizer->id,
            'enable_cash' => true,
            'bank_transfer_instructions' => "Bank: Example Bank\nAccount: 000-000",
            'require_transfer_reference' => true,
            'require_sender_name' => true,
        ], $attributes));
    }

    private function place(array $overrides = []): array
    {
        return app(OrderPlacementService::class)->placeOrder($this->event, array_merge([
            'customer_name' => 'Ref Buyer',
            'customer_phone' => '+18765550123',
            'email' => 'ref@example.test',
            'method' => 'bank',
            'items' => [['menu_item_id' => 'tier-ga', 'quantity' => 1]],
        ], $overrides), $this->buyer);
    }

    private function validProof(): array
    {
        return ['payment_reference' => 'TXN-12345', 'sender_name' => 'Ref Buyer'];
    }

    public function test_manual_order_without_reference_is_rejected_when_host_requires_it(): void
    {
        $this->policy();
        $result = $this->place();

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('transfer reference', $result['error']);
        $this->assertSame(0, Order::allTenants()->count());
        // Inventory must not have been consumed by the rejected attempt.
        $this->assertSame(50, (int) $this->event->fresh()->ticket_tiers[0]['quantity_available']);
    }

    public function test_manual_order_with_valid_reference_and_sender_is_accepted(): void
    {
        $this->policy();
        $result = $this->place($this->validProof() + ['payment_reference' => '  TXN-12345  ']);

        $this->assertTrue($result['success'], $result['error'] ?? 'order placed');
        $order = $result['order'];
        $this->assertSame('TXN-12345', $order->payment_reference); // trimmed before storage
        $this->assertSame('payment_submitted', $order->status); // submitted for review, never auto-paid
        $this->assertSame('awaiting_payment', $order->payment_status ?? 'awaiting_payment');
    }

    public function test_short_or_whitespace_only_reference_is_rejected(): void
    {
        $this->policy();
        foreach (['ab', '   ', 'x'] as $bad) {
            $result = $this->place(['payment_reference' => $bad, 'sender_name' => 'Ref Buyer']);
            $this->assertFalse($result['success'], "reference '{$bad}' should be rejected");
        }
        $this->assertSame(0, Order::allTenants()->count());
    }

    public function test_sender_name_is_required_when_host_requires_it(): void
    {
        $this->policy();
        $result = $this->place(['payment_reference' => 'TXN-12345']);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('name on the transfer', $result['error']);

        $result = $this->place(['payment_reference' => 'TXN-12345', 'sender_name' => 'R']);
        $this->assertFalse($result['success']);

        $this->assertSame(0, Order::allTenants()->count());
    }

    public function test_other_manual_methods_are_held_to_the_same_rule(): void
    {
        $this->policy();
        foreach (['zelle', 'cashapp'] as $method) {
            $result = $this->place(['method' => $method]);
            $this->assertFalse($result['success'], "{$method} should require a reference");
        }
        $this->assertSame(0, Order::allTenants()->count());
    }

    public function test_cash_and_card_are_not_affected_by_the_transfer_reference_rule(): void
    {
        $this->policy();
        $cash = $this->place(['method' => 'cash']);
        $this->assertTrue($cash['success'], $cash['error'] ?? 'cash order placed');
        $this->assertSame('cash', $cash['order']->method);
    }

    public function test_manual_order_without_reference_is_allowed_when_host_does_not_require_it(): void
    {
        $this->policy(['require_transfer_reference' => false, 'require_sender_name' => false]);
        $result = $this->place();

        $this->assertTrue($result['success'], $result['error'] ?? 'order placed');
        $this->assertSame('awaiting_payment', $result['order']->status);
    }

    public function test_existing_policy_defaults_apply_reference_requirement(): void
    {
        // HostPaymentPolicy::create with no flags set: DB defaults require both.
        HostPaymentPolicy::create([
            'organizer_id' => $this->organizer->id,
            'enable_cash' => true,
            'bank_transfer_instructions' => 'Bank: Example Bank',
        ]);
        $this->assertFalse($this->place()['success']);
        $this->assertTrue($this->place($this->validProof())['success']);
    }

    public function test_guest_checkout_http_flow_shows_a_clear_error_and_creates_no_order(): void
    {
        $this->policy();
        $dish = MenuItem::allTenants()->where('event_id', $this->event->id)->firstOrFail();

        $payload = [
            'tiers' => ['tier-ga' => 1],
            'items' => [$dish->id => 1],
            'guest_name' => 'Guest Buyer',
            'guest_email' => 'guest@example.test',
            'guest_phone' => '+18765550999',
            'method' => 'bank',
        ];
        $this->post(route('guest.checkout.save', $this->event), $payload)
            ->assertRedirect(route('guest.checkout.review', $this->event));

        // Quote: 1 × 2000 + 1500 food + 0 packaging = J$3,500.00 → 350000 minor.
        $this->post(route('guest.checkout.place', $this->event), ['quoted_total_minor' => 350000])
            ->assertRedirect(route('guest.checkout.review', $this->event))
            ->assertSessionHas('error');
        $this->assertSame(0, Order::allTenants()->count());

        // Supplying the proof on the details step places the order for review.
        $payload['payment_reference'] = 'TXN-99887';
        $payload['sender_name'] = 'Guest Buyer';
        $this->post(route('guest.checkout.save', $this->event), $payload)
            ->assertRedirect(route('guest.checkout.review', $this->event));
        $this->post(route('guest.checkout.place', $this->event), ['quoted_total_minor' => 350000])
            ->assertRedirect();
        $order = Order::allTenants()->sole();
        $this->assertSame('TXN-99887', $order->payment_reference);
        $this->assertSame('payment_submitted', $order->status);
    }

    public function test_order_api_rejects_manual_order_without_reference_with_json_error(): void
    {
        $this->policy();
        $response = $this->actingAs($this->buyer)
            ->postJson(route('orders.store', 'ref-night'), [
                'customer_name' => 'Ref Buyer',
                'customer_phone' => '+18765550123',
                'method' => 'bank',
                'items' => [['menu_item_id' => 'tier-ga', 'quantity' => 1]],
            ]);

        $response->assertStatus(422)->assertJsonStructure(['error']);
        $this->assertStringContainsString('transfer reference', (string) $response->json('error'));
        $this->assertSame(0, Order::allTenants()->count());
    }

    public function test_order_api_accepts_manual_order_with_reference(): void
    {
        $this->policy();
        $response = $this->actingAs($this->buyer)
            ->postJson(route('orders.store', 'ref-night'), [
                'customer_name' => 'Ref Buyer',
                'customer_phone' => '+18765550123',
                'method' => 'bank',
                'payment_reference' => 'TXN-44556',
                'sender_name' => 'Ref Buyer',
                'items' => [['menu_item_id' => 'tier-ga', 'quantity' => 1]],
            ]);

        $response->assertStatus(201);
        $order = Order::allTenants()->sole();
        $this->assertSame('TXN-44556', $order->payment_reference);
    }
}
