<?php

declare(strict_types=1);

namespace Tests\Payment;

use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Models\Ticket;
use App\Models\TicketResaleListing;
use App\Models\User;
use App\Models\UserRole;
use App\Models\WaitlistEntry;
use App\Services\CashLedgerService;
use App\Services\Events\EventCompletion;
use App\Services\Events\EventPurchaseEligibility;
use App\Services\OrderPlacementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Once an event is over or cancelled it takes no more money, whichever door the request comes through (decision
 * 0014): every purchase route refuses it with the ended notice, the services refuse it again when called directly,
 * and what was already bought stays viewable, refundable and correctable.
 */
class ClosedEventPurchaseLockdownTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private MenuItem $dish;

    private User $host;

    private User $buyer;

    private Carbon $endsAt;

    protected function setUp(): void
    {
        parent::setUp();

        $this->endsAt = now()->addDays(2)->setTime(23, 0)->startOfMinute();
        $organizer = Organizer::create(['name' => 'Lockdown Org', 'slug' => 'lockdown-org']);
        $this->event = Event::allTenants()->create([
            'organizer_id' => $organizer->id,
            'slug' => 'lockdown-night',
            'title' => 'Lockdown Night',
            'date_str' => $this->endsAt->format('l, F j, Y'),
            'time_str' => '6:00 PM - 11:00 PM',
            'advance_order_deadline' => $this->endsAt,
            'event_date_iso' => $this->endsAt->toDateString(),
            'starts_at' => $this->endsAt->copy()->subHours(5),
            'ends_at' => $this->endsAt,
            'timezone' => 'UTC',
            'currency' => 'JMD',
            'venue_name' => 'Pier',
            'venue_address' => 'Kingston',
            'organizer_name' => 'Lockdown Org',
            'organizer_phone' => '+18765550000',
            'status' => 'published',
            'visibility' => 'public',
            'is_ordering_open' => true,
            'supports_food_ordering' => true,
            'ticket_tiers' => [
                ['id' => 'tier-ga', 'name' => 'General Admission', 'priceJMD' => 2000, 'priceUSD' => 13, 'availableStock' => 10, 'maxPerCustomer' => 6],
            ],
        ]);
        $this->event->forceFill(['waitlist_enabled' => true])->save();
        $this->dish = MenuItem::allTenants()->create([
            'organizer_id' => $organizer->id,
            'event_id' => $this->event->id,
            'name' => 'Escovitch Fish',
            'category' => 'Mains',
            'pricing_type' => 'fixed',
            'price_usd' => 10,
            'price_jmd' => 1500,
            'available_stock' => 20,
            'is_active' => true,
        ]);

        $this->host = User::create(['name' => 'Lockdown Host', 'email' => 'lockdown-host@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        UserRole::create(['user_id' => $this->host->id, 'role' => 'event_host', 'is_active' => true, 'assigned_at' => now()]);
        OrganizerUser::create(['organizer_id' => $organizer->id, 'user_id' => $this->host->id, 'role' => 'event_owner', 'is_active' => true]);

        $this->buyer = User::create(['name' => 'Lockdown Buyer', 'email' => 'lockdown-buyer@example.test', 'phone' => '+18765550140', 'password' => bcrypt('password'), 'status' => 'active']);
    }

    private function place(int $tickets, int $portions): array
    {
        $items = array_values(array_filter([
            $tickets > 0 ? ['menu_item_id' => 'tier-ga', 'quantity' => $tickets] : null,
            $portions > 0 ? ['menu_item_id' => $this->dish->id, 'quantity' => $portions] : null,
        ]));

        return app(OrderPlacementService::class)->placeOrder(Event::allTenants()->findOrFail($this->event->id), [
            'customer_name' => 'Lockdown Buyer',
            'customer_phone' => '+1 876 555 0140',
            'method' => 'bank',
            'currency' => 'JMD',
            'items' => $items,
        ], $this->buyer);
    }

    private function placed(int $tickets, int $portions): Order
    {
        $result = $this->place($tickets, $portions);
        $this->assertTrue($result['success'], $result['error'] ?? '');

        return $result['order'];
    }

    private function paidOrder(int $tickets, int $portions): Order
    {
        $order = $this->placed($tickets, $portions);
        $this->actingAs($this->host)->postJson("/api/v1/operations/orders/{$order->id}/payment", ['status' => 'paid'])->assertOk();

        return $order->fresh();
    }

    /**
     * The scheduler completes the event after its end. Ordering is then switched back on, as a mistaken toggle
     * would, to show the lifecycle decides on its own and the old ordering flag is not what stops the sale.
     */
    private function completeEvent(): void
    {
        $this->travelTo($this->endsAt->copy()->addHour());
        $this->assertSame(1, app(EventCompletion::class)->completeEnded());
        Event::allTenants()->whereKey($this->event->id)->update(['is_ordering_open' => true]);
    }

    private function worker(): User
    {
        $user = User::factory()->create(['status' => 'active']);
        EventWorkerAssignment::create([
            'organizer_id' => $this->event->organizer_id,
            'event_id' => $this->event->id,
            'user_id' => $user->id,
            'worker_role' => 'payment_clerk',
            'station_assignment' => 'all',
            'status' => 'active',
            'is_active' => true,
        ]);

        return $user;
    }

    private function assertRefusedPage(TestResponse $response, string $route): void
    {
        $this->assertTrue($response->isRedirect(), "{$route} was not refused: HTTP {$response->getStatusCode()}");
        $response->assertSessionHas('error', EventPurchaseEligibility::CLOSED_MESSAGE);
    }

    private function assertRefusedJson(TestResponse $response): void
    {
        $response->assertStatus(409)->assertJsonPath('error', EventPurchaseEligibility::CLOSED_MESSAGE);
    }

    public function test_every_purchase_route_refuses_a_completed_event_and_no_order_or_payment_is_created(): void
    {
        $pending = $this->placed(0, 1);
        $paid = $this->paidOrder(1, 0);
        $ticket = Ticket::withoutGlobalScopes()->where('order_id', $paid->id)->firstOrFail();
        $clerk = $this->worker();
        $this->completeEvent();
        $ordersBefore = Order::allTenants()->count();
        $id = $this->event->id;

        $buyerPages = [
            ['get', route('checkout.tickets', $id), []],
            ['post', route('checkout.tickets.save', $id), ['tiers' => ['tier-ga' => 1]]],
            ['get', route('checkout.food', $id), []],
            ['post', route('checkout.food.save', $id), ['items' => [$this->dish->id => 1]]],
            ['get', route('checkout.review', $id), []],
            ['post', route('checkout.code.apply', $id), ['discount_code' => 'SAVE10']],
            ['post', route('checkout.waitlist.join', $id), ['tier_id' => 'tier-ga', 'quantity' => 1]],
            ['post', route('checkout.place', $id), ['customer_phone' => '8765550140', 'method' => 'bank', 'quoted_total_minor' => 0]],
            ['post', route('orders.store', 'lockdown-night'), ['customer_name' => 'Lockdown Buyer', 'customer_phone' => '8765550140', 'method' => 'bank', 'items' => [['menu_item_id' => $this->dish->id, 'quantity' => 1]]]],
            ['get', route('events.quick-order', $id), []],
            ['post', route('tickets.modify', $pending), ['items' => [['menu_item_id' => $this->dish->id, 'quantity' => 2]]]],
            ['post', route('resale.store', $ticket->id), []],
        ];
        foreach ($buyerPages as [$method, $url, $payload]) {
            $this->assertRefusedPage($this->actingAs($this->buyer)->{$method}($url, $payload), $url);
        }

        $this->assertRefusedJson($this->actingAs($this->buyer)->postJson(route('events.quick-order.quote', $id), ['quantities' => [$this->dish->id => 1]]));
        $this->assertRefusedJson($this->actingAs($this->buyer)->postJson(route('events.quick-order.place', $id), ['quantities' => [$this->dish->id => 1]]));
        $this->assertRefusedJson($this->actingAs($this->buyer)->postJson(route('api.orders.store', 'lockdown-night'), [
            'customer_name' => 'Lockdown Buyer', 'customer_phone' => '8765550140', 'method' => 'bank', 'items' => [['menu_item_id' => $this->dish->id, 'quantity' => 1]],
        ]));
        $this->assertRefusedJson($this->actingAs($this->buyer)->patchJson(route('api.orders.modify', $pending), ['items' => [['menu_item_id' => $this->dish->id, 'quantity' => 2]]]));

        auth()->logout();
        foreach ([
            ['get', route('guest.checkout.show', $id), []],
            ['post', route('guest.checkout.save', $id), ['tiers' => ['tier-ga' => 1]]],
            ['post', route('guest.checkout.code.apply', $id), ['discount_code' => 'SAVE10']],
            ['post', route('guest.checkout.place', $id), ['guest_email' => 'walk@example.test']],
        ] as [$method, $url, $payload]) {
            $this->assertRefusedPage($this->{$method}($url, $payload), $url);
        }

        $this->assertRefusedPage($this->actingAs($clerk)->post(route('worker.walk-up', $id), [
            'customer_name' => 'Rory Walkup', 'customer_phone' => '+1 876 555 0199', 'items' => [['id' => 'tier-ga', 'quantity' => 1]], 'amount_tendered' => '60.00',
        ]), 'worker.walk-up');

        $this->assertSame($ordersBefore, Order::allTenants()->count());
        $this->assertSame(0, TicketResaleListing::query()->count());
        $this->assertSame(0, WaitlistEntry::query()->count());
        $this->assertSame(1, $pending->fresh()->items()->sum('quantity'));
    }

    public function test_the_services_refuse_even_when_no_route_is_in_the_way(): void
    {
        $pending = $this->placed(0, 1);
        $pending->forceFill(['method' => 'card'])->save();
        config(['payments.stripe.secret_key' => 'sk_test_lockdown', 'payments.stripe.publishable_key' => 'pk_test_lockdown']);
        $this->completeEvent();

        $result = $this->place(1, 0);
        $this->assertFalse($result['success']);
        $this->assertSame(EventPurchaseEligibility::CLOSED_MESSAGE, $result['error']);
        $this->assertSame(409, $result['status_code']);

        // Starting a card payment for an order placed before the end is refused too.
        $this->actingAs($this->buyer)->get(route('tickets.pay-card', $pending))
            ->assertRedirect(route('tickets.show', $pending))
            ->assertSessionHas('error', EventPurchaseEligibility::CLOSED_MESSAGE);
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_an_ended_event_is_closed_before_the_scheduler_stamps_it_and_a_live_one_still_sells(): void
    {
        $this->travelTo($this->endsAt->copy()->subMinute());
        $this->assertTrue($this->place(0, 1)['success'], 'A live event must still sell.');

        $this->travelTo($this->endsAt->copy()->addMinute());
        $this->assertNull(Event::allTenants()->findOrFail($this->event->id)->completed_at);
        $result = $this->place(0, 1);
        $this->assertFalse($result['success']);
        $this->assertSame(EventPurchaseEligibility::CLOSED_MESSAGE, $result['error']);
    }

    public function test_a_cancelled_event_is_refused_with_the_cancellation_notice(): void
    {
        Event::allTenants()->whereKey($this->event->id)->update(['status' => 'cancelled']);

        $this->actingAs($this->buyer)->postJson(route('api.orders.store', 'lockdown-night'), [
            'customer_name' => 'Lockdown Buyer', 'customer_phone' => '8765550140', 'method' => 'bank', 'items' => [['menu_item_id' => $this->dish->id, 'quantity' => 1]],
        ])->assertStatus(409)->assertJsonPath('error', EventPurchaseEligibility::CANCELLED_MESSAGE);
    }

    public function test_the_event_page_shows_the_ended_notice_and_no_purchase_controls(): void
    {
        $this->completeEvent();

        $this->actingAs($this->buyer)->get(route('events.show', $this->event->id))
            ->assertOk()
            ->assertSee(EventPurchaseEligibility::CLOSED_MESSAGE)
            ->assertSee('Escovitch Fish')
            ->assertDontSee('btn-blade-purchase-tickets', false)
            ->assertDontSee(route('checkout.tickets', $this->event->id), false)
            ->assertDontSee(route('checkout.food', $this->event->id), false)
            ->assertDontSee('eb-buy-bar', false);
    }

    public function test_an_upcoming_event_still_shows_its_purchase_controls_and_checks_out(): void
    {
        $this->actingAs($this->buyer)->get(route('events.show', $this->event->id))
            ->assertOk()
            ->assertSee('btn-blade-purchase-tickets', false)
            ->assertSee('General Admission')
            ->assertSee('Escovitch Fish')
            ->assertDontSee(EventPurchaseEligibility::CLOSED_MESSAGE);

        $this->actingAs($this->buyer)->get(route('checkout.tickets', $this->event->id))->assertOk();
        $this->assertTrue($this->place(1, 1)['success']);
    }

    public function test_existing_orders_stay_viewable_refundable_and_correctable_after_the_event_ends(): void
    {
        $paid = $this->paidOrder(1, 1);
        $pending = $this->placed(0, 1);
        $ledgerPaid = $this->paidOrder(0, 1);
        $this->completeEvent();

        // The buyer's receipt and ticket stay available.
        $this->actingAs($this->buyer)->get(route('tickets.show', $paid))->assertOk();
        $this->actingAs($this->buyer)->get(route('tickets.invoice', $paid))->assertOk();

        // A payment reference for an order placed before the end still settles it.
        $this->actingAs($this->buyer)->post(route('tickets.payment-reference', $pending), ['payment_reference' => 'BANK-12345'])
            ->assertSessionHas('success');

        // The host's payment correction on that order still applies.
        $this->actingAs($this->host)->postJson("/api/v1/operations/orders/{$pending->id}/payment", ['status' => 'paid'])->assertOk();
        $this->assertSame('paid', $pending->fresh()->status);

        // A refund request and its approval still go through.
        $this->actingAs($this->buyer)->post(route('tickets.refund-request.store', $paid), ['reason' => 'Could not attend in the end'])
            ->assertSessionHas('success');
        $request = RefundRequest::where('order_id', $paid->id)->sole();
        $this->actingAs($this->host)->post(route('host.refund-requests.review', $request), ['decision' => 'approved', 'reason' => 'Goodwill'])
            ->assertSessionHas('success');
        $this->assertSame(RefundRequest::COMPLETED, $request->fresh()->status);

        // A direct ledger refund (the host's cancellation path) still records.
        app(CashLedgerService::class)->refundOrder($this->host, $ledgerPaid->id, (float) $ledgerPaid->amount_paid, 'Event closed early', 'lockdown-refund');
        $this->assertSame('refunded', $ledgerPaid->fresh()->status);
    }
}
