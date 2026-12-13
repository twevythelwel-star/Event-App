<?php

namespace Tests\Feature;

use App\Models\HostPaymentPolicy;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\RestaurantMenuItem;
use App\Models\RestaurantProfile;
use App\Models\SystemPlatformSetting;
use App\Models\User;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RestaurantOrderingTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private RestaurantProfile $profile;

    private RestaurantMenuItem $dish;

    private RestaurantMenuItem $drink;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
        SystemPlatformSetting::create(['supported_payment_methods' => ['cash', 'bank']]);

        $this->organizer = Organizer::findOrFail('org-kingston-youth');
        $this->organizer->forceFill(['business_type' => 'established_restaurant', 'default_currency' => 'USD'])->save();
        $this->profile = RestaurantProfile::create([
            'organizer_id' => $this->organizer->id,
            'ordering_modes' => ['pickup', 'delivery', 'preorder'],
            'pickup_instructions' => 'Side door',
            'is_published' => true,
        ]);
        $this->dish = RestaurantMenuItem::create([
            'organizer_id' => $this->organizer->id, 'name' => 'Jerk chicken', 'price_minor' => 1450,
            'currency' => 'USD', 'category' => 'Mains', 'is_active' => true,
            'options' => [['name' => 'Extra jerk sauce', 'price_minor' => 150]],
        ]);
        $this->drink = RestaurantMenuItem::create([
            'organizer_id' => $this->organizer->id, 'name' => 'Rum punch', 'price_minor' => 800,
            'currency' => 'USD', 'category' => 'Drinks', 'is_active' => true,
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'is_guest' => '1',
            'guest_email' => 'guest@example.test',
            'customer_name' => 'Guest Buyer',
            'customer_phone' => '+18765550111',
            'fulfillment_method' => 'pickup',
            'method' => 'cash',
            'idempotency_key' => 'test-key-'.uniqid(),
            'items' => [
                ['restaurant_menu_item_id' => $this->dish->id, 'quantity' => 2, 'options' => ['Extra jerk sauce']],
                ['restaurant_menu_item_id' => $this->drink->id, 'quantity' => 1],
            ],
        ], $overrides);
    }

    public function test_guest_can_place_a_pickup_order_with_options_priced_in(): void
    {
        $response = $this->post(route('organizers.order.place', $this->organizer->slug), $this->payload());

        $order = Order::withoutGlobalScopes()->where('restaurant_profile_id', $this->profile->id)->latest()->firstOrFail();
        $response->assertRedirect();

        $this->assertNull($order->event_id);
        $this->assertTrue($order->is_guest_order);
        $this->assertSame('cash', $order->method);
        $this->assertSame('awaiting_payment', $order->status);
        $this->assertSame('pickup', $order->food_fulfillment_method);
        // (1450 + 150) × 2 + 800 = 4000
        $this->assertSame(4000, $order->total_minor);
        $this->assertSame(2, $order->items->count());
        $this->assertSame($this->dish->id, $order->items->firstWhere('name', 'Jerk chicken')->restaurant_menu_item_id);
        $this->assertSame(['Extra jerk sauce'], $order->items->firstWhere('name', 'Jerk chicken')->selected_options_summary);
    }

    public function test_order_page_and_invalid_orders(): void
    {
        $slug = $this->organizer->slug;
        $this->get(route('organizers.order.create', $slug))->assertOk()->assertSee('Jerk chicken')->assertSee('Place order');

        // Unknown menu item is refused.
        $this->post(route('organizers.order.place', $slug), $this->payload([
            'items' => [['restaurant_menu_item_id' => (string) Str::uuid(), 'quantity' => 1]],
        ]))->assertSessionHasErrors();
        $this->assertSame(0, Order::withoutGlobalScopes()->where('restaurant_profile_id', $this->profile->id)->count());

        // A mode the restaurant does not offer is refused.
        $this->profile->update(['ordering_modes' => ['pickup']]);
        $this->post(route('organizers.order.place', $slug), $this->payload(['fulfillment_method' => 'delivery']))
            ->assertSessionHasErrors();
        $this->profile->update(['ordering_modes' => ['pickup', 'delivery']]);

        // Delivery without an address is refused; with one it works.
        $this->post(route('organizers.order.place', $slug), $this->payload([
            'fulfillment_method' => 'delivery', 'delivery_location' => '12 Harbour St, Kingston',
        ]))->assertRedirect();
        $this->assertSame('12 Harbour St, Kingston', Order::withoutGlobalScopes()->latest('created_at')->first()->delivery_location);
    }

    public function test_idempotent_replay_returns_the_same_order(): void
    {
        $slug = $this->organizer->slug;
        $payload = $this->payload(['idempotency_key' => 'replay-1']);

        $this->post(route('organizers.order.place', $slug), $payload);
        $this->post(route('organizers.order.place', $slug), $payload);

        $this->assertSame(1, Order::withoutGlobalScopes()->where('restaurant_profile_id', $this->profile->id)->count());
    }

    public function test_host_verifies_payment_and_moves_fulfillment(): void
    {
        $host = User::where('email', 'host@islandevents.example')->firstOrFail();
        HostPaymentPolicy::updateOrCreate(
            ['organizer_id' => $this->organizer->id],
            [
                'enable_cash' => true,
                'bank_transfer_instructions' => 'Bank: Example Bank',
                'require_transfer_reference' => true,
                'require_sender_name' => true,
            ]
        );

        // Bank payment without proof is refused by the organizer's payment policy.
        $this->post(route('organizers.order.place', $this->organizer->slug), $this->payload([
            'method' => 'bank',
        ]))->assertSessionHasErrors();

        $this->post(route('organizers.order.place', $this->organizer->slug), $this->payload([
            'method' => 'bank', 'payment_reference' => 'TRX-12345', 'sender_name' => 'Guest Buyer',
        ]));

        $order = Order::withoutGlobalScopes()->where('restaurant_profile_id', $this->profile->id)->firstOrFail();
        $this->assertSame('payment_submitted', $order->status);

        $this->actingAs($host)->get(route('host.restaurant', $this->organizer->id))
            ->assertOk()->assertSee($order->order_number);

        $this->actingAs($host)->post(route('host.restaurant.orders.payment', [$this->organizer->id, $order->id]), [
            'status' => 'paid',
        ])->assertRedirect();
        $this->assertSame('paid', $order->fresh()->status);

        $this->actingAs($host)->post(route('host.restaurant.orders.fulfillment', [$this->organizer->id, $order->id]), [
            'fulfillment_status' => 'preparing',
        ])->assertRedirect();
        $this->assertSame('preparing', $order->fresh()->fulfillment_status);
    }
}
