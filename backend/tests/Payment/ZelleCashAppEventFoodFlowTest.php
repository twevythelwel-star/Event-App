<?php

namespace Tests\Payment;

use App\Models\Event;
use App\Models\HostPaymentPolicy;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Database\Seeders\UsLocationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ZelleCashAppEventFoodFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([UsLocationSeeder::class, FishFryEventsSeeder::class, DemoAccountsSeeder::class]);

        $this->host = User::where('email', 'host@islandevents.example')->firstOrFail();
        $this->approveHostForPublishing($this->host);

        $this->buyer = User::where('email', 'attendee@islandevents.example')->firstOrFail();
    }

    public function test_wizard_and_studio_expose_zelle_and_cashapp_setup_fields(): void
    {
        $this->actingAs($this->host)->get(route('events.create.wizard'))
            ->assertOk()
            ->assertSee('Payment options — Zelle, Cash App & pickup')
            ->assertSee('name="zelle_handle"', false)
            ->assertSee('name="cashapp_handle"', false)
            ->assertSee('name="require_transfer_reference"', false);

        $this->actingAs($this->host)->get(route('events.create'))
            ->assertOk()
            ->assertSee('Payments — Zelle, Cash App & pickup')
            ->assertSee('name="zelle_handle"', false)
            ->assertSee('name="cashapp_handle"', false)
            ->assertSee('name="require_sender_name"', false);
    }

    public function test_host_sets_up_zelle_and_cashapp_during_event_creation_and_customer_pays_for_food_with_verification(): void
    {
        $createPayload = [
            'title' => 'Harbor Jerk & Seafood Cookout',
            'tagline' => 'Pre-order plates with Zelle or Cash App',
            'description' => 'Freshly grilled jerk chicken, escovitch snapper, and festival plates available for advance food pre-order.',
            'category' => 'Food',
            'event_date_iso' => now()->addDays(21)->toDateString(),
            'start_time' => '16:00',
            'end_time' => '22:00',
            'timezone' => 'America/New_York',
            'venue_name' => 'Bayfront Pavilion',
            'street_address' => '401 Biscayne Blvd',
            'city' => 'Miami',
            'state_code' => 'FL',
            'zip_code' => '33132',
            'country_code' => 'US',
            'currency' => 'USD',
            'organizer_name' => 'Kingston Youth Collective',
            'organizer_phone' => '+1 305 555 0142',
            'organizer_email' => 'host@islandevents.example',
            'advance_order_deadline' => now()->addDays(14)->format('Y-m-d\TH:i'),
            'supports_food_ordering' => '1',
            'food_ordering_mode' => 'preorder',
            'food_fulfillment' => 'pickup',
            'refund_policy_deadline_hours' => 24,
            'refund_policy_notes' => 'Full refund up to 24 hours before food prep begins.',
            'status' => 'published',
            'creation_key' => (string) Str::uuid(),
            // Host Zelle & Cash App setup directly during event creation
            'payment_policy_submitted' => '1',
            'enable_cash' => '1',
            'enable_zelle' => '1',
            'zelle_handle' => 'kitchen@islandevents.example',
            'zelle_instructions' => 'Include your food order code in the Zelle memo.',
            'enable_cashapp' => '1',
            'cashapp_handle' => 'IslandKitchen305',
            'cash_app_instructions' => 'Put your food order code in the For note.',
            'require_transfer_reference' => '1',
            'require_sender_name' => '1',
            // Starter food menu items (food-only event, no paid admission required)
            'menu_items' => [
                [
                    'name' => 'Jerk Chicken Dinner Plate',
                    'category' => 'Meals',
                    'price_usd' => '16.00',
                    'price_jmd' => 2500,
                    'pricing_type' => 'fixed',
                    'description' => 'Served with rice and peas and sweet plantain.',
                    'available_stock' => 40,
                    'allow_special_instructions' => '1',
                ],
                [
                    'name' => 'Sorrel Ginger Cooler',
                    'category' => 'Drinks',
                    'price_usd' => '5.00',
                    'price_jmd' => 800,
                    'pricing_type' => 'fixed',
                    'description' => 'Chilled house sorrel with fresh ginger.',
                    'available_stock' => 60,
                    'allow_special_instructions' => '0',
                ],
            ],
        ] + $this->eventComplianceFields() + $this->eventArrangementFields(true);

        $response = $this->actingAs($this->host)->post(route('events.store'), $createPayload);

        $event = Event::withoutGlobalScopes()->where('title', 'Harbor Jerk & Seafood Cookout')->firstOrFail();
        $response->assertRedirect(route('events.edit', $event->id));
        $this->assertSame('published', $event->status);
        $this->assertTrue($event->is_ordering_open);

        $policy = HostPaymentPolicy::where('organizer_id', $event->organizer_id)->firstOrFail();
        $this->assertTrue($policy->enable_zelle);
        $this->assertTrue($policy->enable_cashapp);
        $this->assertSame('kitchen@islandevents.example', $policy->zelle_handle);
        $this->assertSame('$IslandKitchen305', $policy->cashapp_handle);
        $this->assertTrue($policy->require_transfer_reference);
        $this->assertTrue($policy->require_sender_name);

        // Edit page pre-fills the configured Zelle and Cash App handles
        $this->actingAs($this->host)->get(route('events.edit', $event->id))
            ->assertOk()
            ->assertSee('kitchen@islandevents.example')
            ->assertSee('$IslandKitchen305');

        // Public event page shows Zelle & Cash App for food ordering
        $this->actingAs($this->buyer)->get(route('events.show', $event->id))
            ->assertOk()
            ->assertSee('Zelle')
            ->assertSee('Cash App transfer')
            ->assertSee('Order Food');

        // Customer orders food ONLY (2 plates + 1 drink = $37.00 = 3700 minor units)
        $plate = MenuItem::withoutGlobalScopes()->where('event_id', $event->id)->where('name', 'Jerk Chicken Dinner Plate')->firstOrFail();
        $drink = MenuItem::withoutGlobalScopes()->where('event_id', $event->id)->where('name', 'Sorrel Ginger Cooler')->firstOrFail();

        $this->actingAs($this->buyer)->get(route('checkout.food', $event))
            ->assertOk()
            ->assertSee('Jerk Chicken Dinner Plate');

        $this->actingAs($this->buyer)->post(route('checkout.food.save', $event), [
            'items' => [
                $plate->id => ['quantity' => 2, 'instructions' => 'Extra jerk sauce on the side'],
                $drink->id => ['quantity' => 1],
            ],
            'food' => ['method' => 'pickup'],
        ])->assertRedirect(route('checkout.review', $event));

        // Checkout review displays Zelle & Cash App handles + verification inputs
        $reviewHtml = $this->actingAs($this->buyer)->get(route('checkout.review', $event))
            ->assertOk()
            ->assertSee('kitchen@islandevents.example')
            ->assertSee('$IslandKitchen305')
            ->assertSee('Payment verification')
            ->assertSee('Zelle / Cash App confirmation or transaction number')
            ->getContent();

        preg_match('/name="quoted_total_minor"\s+value="(\d+)"/', $reviewHtml, $matches);
        $quotedMinor = (int) ($matches[1] ?? 3700);

        // Submitting Cash App without verification is rejected because require_transfer_reference is enabled
        $this->actingAs($this->buyer)->post(route('checkout.place', $event), [
            'customer_name' => 'Alex Attendee',
            'customer_phone' => '+1 305 555 0199',
            'method' => 'cashapp',
            'quoted_total_minor' => $quotedMinor,
        ])->assertRedirect()->assertSessionHas('error');

        // Submitting Cash App WITH verification places the food order in payment_submitted
        $placeResponse = $this->actingAs($this->buyer)->post(route('checkout.place', $event), [
            'customer_name' => 'Alex Attendee',
            'customer_phone' => '+1 305 555 0199',
            'method' => 'cashapp',
            'payment_reference' => 'CASHAPP-TXN-88421',
            'sender_name' => '$AlexDines',
            'quoted_total_minor' => $quotedMinor,
        ]);

        $order = Order::withoutGlobalScopes()->where('event_id', $event->id)->sole();
        $placeResponse->assertRedirect(route('tickets.show', $order));
        $this->assertSame('cashapp', $order->method);
        $this->assertSame('payment_submitted', $order->status);
        $this->assertSame('CASHAPP-TXN-88421', $order->payment_reference);
        $this->assertSame('$AlexDines', $order->sender_name);
        $this->assertSame(0, (int) $order->amount_paid_minor);

        // Order / pass page shows food pass, Cash App handle, and submitted reference
        $this->actingAs($this->buyer)->get(route('tickets.show', $order))
            ->assertOk()
            ->assertSee('Advance Food Pre-Order Pass')
            ->assertSee('$IslandKitchen305')
            ->assertSee('CASHAPP-TXN-88421');

        // Host dashboard shows the Cash App food payment in Payments to review
        $this->actingAs($this->host)->get(route('host.dashboard'))
            ->assertOk()
            ->assertSee($order->order_number)
            ->assertSee('Cash App')
            ->assertSee('CASHAPP-TXN-88421')
            ->assertSee('$AlexDines');

        // Host verifies the Cash App payment -> order becomes paid and QR unlocks
        $this->actingAs($this->host)
            ->postJson("/api/v1/operations/orders/{$order->id}/payment", ['status' => 'paid'])
            ->assertOk();

        $order->refresh();
        $this->assertSame('paid', $order->status);
        $this->assertSame($quotedMinor, (int) $order->amount_paid_minor);
    }

    public function test_zelle_post_checkout_and_guest_food_verification_flows_work_and_validate_handles(): void
    {
        // Validation rejects enabling Zelle on event setup with no handle or instructions
        $this->actingAs($this->host)->from(route('events.create'))->post(route('events.store'), [
            'title' => 'Missing Zelle Handle Event',
            'status' => 'draft',
            'payment_policy_submitted' => '1',
            'enable_zelle' => '1',
            'zelle_handle' => '',
            'zelle_instructions' => '',
            'creation_key' => (string) Str::uuid(),
        ] + $this->eventComplianceFields())->assertSessionHasErrors('zelle_handle');

        // Create published USD event with Zelle enabled and post-checkout verification allowed
        $event = Event::withoutGlobalScopes()->where('id', 'evt-miami-fish-fry')->first()
            ?? Event::withoutGlobalScopes()->where('organizer_id', 'org-kingston-youth')->where('status', 'published')->firstOrFail();
        $event->forceFill(['currency' => 'USD', 'supports_food_ordering' => true, 'is_ordering_open' => true])->save();

        $dish = MenuItem::withoutGlobalScopes()->where('event_id', $event->id)->where('is_active', true)->where('pricing_type', 'fixed')->first()
            ?? MenuItem::withoutGlobalScopes()->create([
                'organizer_id' => $event->organizer_id,
                'event_id' => $event->id,
                'name' => 'Escovitch Snapper Box',
                'category' => 'Meals',
                'pricing_type' => 'fixed',
                'price_usd' => 18.00,
                'price_jmd' => 2800,
                'available_stock' => 25,
                'is_active' => true,
            ]);

        HostPaymentPolicy::updateOrCreate(
            ['organizer_id' => $event->organizer_id],
            [
                'enable_cash' => true,
                'enable_zelle' => true,
                'zelle_handle' => 'zelle@islandevents.example',
                'zelle_instructions' => 'Use your ticket code as memo.',
                'enable_cashapp' => true,
                'cashapp_handle' => '$IslandYouth',
                'require_transfer_reference' => false,
                'require_sender_name' => false,
            ]
        );

        // 1. Authenticated customer places food order via Zelle first, then submits verification on order page
        $this->actingAs($this->buyer)->post(route('checkout.food.save', $event), [
            'items' => [$dish->id => ['quantity' => 1]],
            'food' => ['method' => 'pickup'],
        ])->assertRedirect(route('checkout.review', $event));

        $reviewHtml = $this->actingAs($this->buyer)->get(route('checkout.review', $event))->assertOk()->getContent();
        preg_match('/name="quoted_total_minor"\s+value="(\d+)"/', $reviewHtml, $matches);
        $quotedMinor = (int) ($matches[1] ?? 1800);

        $this->actingAs($this->buyer)->post(route('checkout.place', $event), [
            'customer_name' => 'Alex Attendee',
            'customer_phone' => '+1 305 555 0199',
            'method' => 'zelle',
            'quoted_total_minor' => $quotedMinor,
        ])->assertRedirect();

        $authOrder = Order::withoutGlobalScopes()->where('event_id', $event->id)->where('user_id', $this->buyer->id)->latest('created_at')->firstOrFail();
        $this->assertSame('awaiting_payment', $authOrder->status);

        $this->actingAs($this->buyer)->post(route('tickets.payment-reference', $authOrder), [
            'payment_reference' => 'ZELLE-POST-55192',
            'sender_name' => 'Alex Attendee',
        ])->assertRedirect();

        $authOrder->refresh();
        $this->assertSame('payment_submitted', $authOrder->status);
        $this->assertSame('ZELLE-POST-55192', $authOrder->payment_reference);

        // 2. Guest customer orders food via Zelle and enters verification on the guest review page
        $this->app['auth']->forgetGuards();
        $policy = HostPaymentPolicy::where('organizer_id', $event->organizer_id)->firstOrFail();
        $policy->update(['require_transfer_reference' => true, 'require_sender_name' => true]);

        $this->post(route('guest.checkout.save', $event), [
            'items' => [$dish->id => 1],
            'guest_name' => 'Jordan Guest',
            'guest_email' => 'jordan.guest@example.test',
            'guest_phone' => '+1 305 555 0188',
            'method' => 'zelle',
        ])->assertRedirect(route('guest.checkout.review', $event));

        $guestReviewHtml = $this->get(route('guest.checkout.review', $event))
            ->assertOk()
            ->assertSee('zelle@islandevents.example')
            ->assertSee('Payment verification')
            ->getContent();

        preg_match('/name="quoted_total_minor"\s+value="(\d+)"/', $guestReviewHtml, $guestMatches);
        $guestQuotedMinor = (int) ($guestMatches[1] ?? $quotedMinor);

        $this->post(route('guest.checkout.place', $event), [
            'quoted_total_minor' => $guestQuotedMinor,
            'payment_reference' => 'ZELLE-GUEST-90123',
            'sender_name' => 'Jordan Guest',
        ])->assertRedirect();

        $guestOrder = Order::withoutGlobalScopes()->where('guest_email', 'jordan.guest@example.test')->sole();
        $this->assertSame('zelle', $guestOrder->method);
        $this->assertSame('payment_submitted', $guestOrder->status);
        $this->assertSame('ZELLE-GUEST-90123', $guestOrder->payment_reference);
        $this->assertSame('Jordan Guest', $guestOrder->sender_name);
    }
}
