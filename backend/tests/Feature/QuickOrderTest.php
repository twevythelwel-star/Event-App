<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\TenantRole;
use App\Models\Event;
use App\Models\HostPaymentPolicy;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\Payment;
use App\Models\SystemPlatformSetting;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 1-tap mid-event food ordering: ticket holders get an exact quote for the Apple Pay / Google Pay sheet, the order
 * is placed as an unpaid card order with a Stripe PaymentIntent (only the webhook marks it paid), and hosts print
 * table cards whose QR opens it with the table filled in.
 */
class QuickOrderTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private Event $event;

    private MenuItem $jerk;

    private User $attendee;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'payments.stripe.secret_key' => 'sk_test_not_real',
            'payments.stripe.publishable_key' => 'pk_test_not_real',
            'payments.stripe.webhook_secret' => 'whsec_not_real',
            'payments.stripe.api_base' => 'https://stripe.test',
        ]);
        SystemPlatformSetting::create(['supported_payment_methods' => ['card', 'cash'], 'payment_processors' => ['stripe' => true]]);

        $this->organizer = Organizer::create(['name' => 'Food Org', 'slug' => 'food-org', 'status' => 'active']);
        HostPaymentPolicy::create(['organizer_id' => $this->organizer->id, 'enable_card' => true, 'enable_cash' => true]);
        $this->event = Event::allTenants()->create([
            'organizer_id' => $this->organizer->id, 'slug' => 'food-fest', 'title' => 'Food Fest',
            'date_str' => 'Today', 'time_str' => 'Now', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHours(5),
            'venue_name' => 'Park', 'venue_address' => 'Kingston', 'organizer_name' => 'Food Org',
            'organizer_phone' => '+18765550000', 'advance_order_deadline' => now()->addHours(4), 'currency' => 'USD',
            'status' => 'published', 'is_ordering_open' => true, 'supports_food_ordering' => true,
            'food_fulfillment' => 'pickup_and_delivery',
        ]);
        $this->jerk = MenuItem::withoutGlobalScopes()->create([
            'organizer_id' => $this->organizer->id, 'event_id' => $this->event->id, 'name' => 'Jerk Chicken',
            'category' => 'mains', 'pricing_type' => 'fixed', 'price_usd' => 12, 'available_stock' => 40, 'is_active' => true,
        ]);

        $this->attendee = User::factory()->create(['status' => 'active', 'phone' => '+18765550123']);
        Order::withoutGlobalScopes()->create([
            'organizer_id' => $this->organizer->id, 'event_id' => $this->event->id, 'user_id' => $this->attendee->id,
            'order_number' => 'ORD-100001', 'ticket_code' => 'SFF-ABCD1234', 'customer_name' => $this->attendee->name,
            'email' => $this->attendee->email, 'customer_phone' => '+18765550123', 'method' => 'cash', 'status' => 'paid',
            'currency' => 'USD', 'subtotal_minor' => 2500, 'subtotal' => '25.00', 'total_minor' => 2500, 'total_amount' => '25.00',
            'amount_paid_minor' => 2500, 'secure_ticket_token' => 'tok_'.bin2hex(random_bytes(14)),
        ]);
    }

    public function test_a_ticket_holder_gets_an_exact_quote_and_an_unpaid_card_order_with_a_payment_intent(): void
    {
        Http::fake(['stripe.test/*' => Http::response(['id' => 'pi_quick_1', 'client_secret' => 'pi_quick_1_secret_x'], 200)]);
        $items = ['items' => [$this->jerk->id => 2], 'table' => '12'];

        $ticketOrder = Order::withoutGlobalScopes()->where('order_number', 'ORD-100001')->sole();
        $this->actingAs($this->attendee)->get(route('tickets.show', $ticketOrder))
            ->assertOk()->assertSee(route('events.quick-order', $this->event->id), false);

        $this->actingAs($this->attendee)->get(route('events.quick-order', [$this->event->id, 'table' => '12']))
            ->assertOk()->assertSee('Table 12')->assertSee('Jerk Chicken')->assertSee('express-checkout', false);

        $quote = $this->actingAs($this->attendee)->postJson(route('events.quick-order.quote', $this->event->id), $items)
            ->assertOk()->assertJsonPath('problems', [])->json();
        $this->assertGreaterThanOrEqual(2400, $quote['total_minor']);

        $placed = $this->actingAs($this->attendee)->postJson(route('events.quick-order.place', $this->event->id),
            $items + ['idempotency_key' => '3f1c1f0e-6f43-4c47-9a39-0a3c3b0f1d11'])
            ->assertOk()->assertJsonPath('client_secret', 'pi_quick_1_secret_x')->json();

        $order = Order::withoutGlobalScopes()->where('method', 'card')->sole();
        $this->assertSame($quote['total_minor'], (int) $order->total_minor, 'the wallet sheet shows exactly what is charged');
        $this->assertSame($placed['total_minor'], (int) $order->total_minor);
        $this->assertNotSame('paid', $order->status, 'only the Stripe webhook settles the order');
        $this->assertSame('Table 12', $order->delivery_location);
        $this->assertSame(1, Payment::where('order_id', $order->id)->count());
        Http::assertSent(fn ($request) => str_contains($request->url(), '/v1/payment_intents')
            && (int) $request['amount'] === (int) $order->total_minor);
    }

    public function test_people_without_a_ticket_cannot_quick_order_and_closed_events_take_no_payment(): void
    {
        $stranger = User::factory()->create(['status' => 'active']);
        $this->actingAs($stranger)->get(route('events.quick-order', $this->event->id))->assertForbidden();
        $this->actingAs($stranger)->postJson(route('events.quick-order.place', $this->event->id), ['items' => [$this->jerk->id => 1]])
            ->assertForbidden();

        $this->event->forceFill(['is_ordering_open' => false])->save();
        Http::fake();
        $this->actingAs($this->attendee)->postJson(route('events.quick-order.place', $this->event->id), ['items' => [$this->jerk->id => 1]])
            ->assertStatus(422);
        Http::assertNothingSent();
        $this->assertSame(0, Order::withoutGlobalScopes()->where('method', 'card')->count());
    }

    public function test_host_prints_table_cards_that_link_to_quick_ordering_for_that_table(): void
    {
        $host = User::factory()->create(['status' => 'active']);
        UserRole::create(['user_id' => $host->id, 'role' => AccountType::EVENT_HOST->value]);
        OrganizerUser::create(['organizer_id' => $this->organizer->id, 'user_id' => $host->id,
            'role' => TenantRole::EVENT_OWNER->value, 'is_active' => true]);

        $this->actingAs($host)->get(route('host.events.table-cards', [$this->event->id, 'from' => 5, 'to' => 7]))
            ->assertOk()->assertSee('Table 5')->assertSee('Table 7')->assertDontSee('Table 8')->assertSee('Scan to order food');
    }

    public function test_table_card_ranges_are_validated_and_another_organizers_event_answers_404_first(): void
    {
        $host = User::factory()->create(['status' => 'active']);
        UserRole::create(['user_id' => $host->id, 'role' => AccountType::EVENT_HOST->value]);
        OrganizerUser::create(['organizer_id' => $this->organizer->id, 'user_id' => $host->id,
            'role' => TenantRole::EVENT_OWNER->value, 'is_active' => true]);

        $this->actingAs($host)->get(route('host.events.table-cards', [$this->event->id, 'from' => 0]))
            ->assertSessionHasErrors('from');
        $this->actingAs($host)->get(route('host.events.table-cards', [$this->event->id, 'to' => 1000]))
            ->assertSessionHasErrors('to');

        $outsider = User::factory()->create(['status' => 'active']);
        UserRole::create(['user_id' => $outsider->id, 'role' => AccountType::EVENT_HOST->value]);
        $otherOrganizer = Organizer::create(['name' => 'Other Org', 'slug' => 'other-org', 'status' => 'active']);
        OrganizerUser::create(['organizer_id' => $otherOrganizer->id, 'user_id' => $outsider->id,
            'role' => TenantRole::EVENT_OWNER->value, 'is_active' => true]);

        $this->actingAs($outsider)->get(route('host.events.table-cards', [$this->event->id, 'from' => 0]))
            ->assertNotFound();
    }
}
