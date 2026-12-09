<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CashPayment;
use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Walk-up Box Office / Kitchen POS at the staff terminal: a desk sale is a real, paid, receipted order that
 * belongs to no account (never the clerk's), or nothing at all.
 */
class WalkUpPosTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private MenuItem $patty;

    protected function setUp(): void
    {
        parent::setUp();

        $organizer = Organizer::create(['name' => 'Gate Org', 'slug' => 'gate-org', 'status' => 'active']);
        $this->event = Event::allTenants()->create([
            'organizer_id' => $organizer->id,
            'slug' => 'door-night',
            'title' => 'Door Night',
            'date_str' => 'Saturday, December 19, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'starts_at' => now()->addDays(10)->setTime(18, 0),
            'ends_at' => now()->addDays(10)->setTime(23, 0),
            'venue_name' => 'Pier',
            'venue_address' => 'Kingston',
            'organizer_name' => 'Gate Org',
            'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addDays(9),
            'currency' => 'USD',
            'status' => 'published',
            'is_ordering_open' => true,
            'supports_food_ordering' => true,
            'ticket_tiers' => [
                ['id' => 'ga', 'name' => 'General Admission', 'price_usd' => 25, 'quantity_available' => 2, 'max_per_order' => 6],
            ],
        ]);
        $this->patty = MenuItem::withoutGlobalScopes()->create([
            'organizer_id' => $organizer->id,
            'event_id' => $this->event->id,
            'name' => 'Beef Patty',
            'category' => 'mains',
            'pricing_type' => 'fixed',
            'price_usd' => 5,
            'available_stock' => 50,
            'is_active' => true,
        ]);
    }

    private function worker(string $role): User
    {
        $user = User::factory()->create(['status' => 'active']);
        EventWorkerAssignment::create([
            'organizer_id' => $this->event->organizer_id,
            'event_id' => $this->event->id,
            'user_id' => $user->id,
            'worker_role' => $role,
            'station_assignment' => 'all',
            'status' => 'active',
            'is_active' => true,
        ]);

        return $user;
    }

    public function test_box_office_clerk_sells_tickets_for_cash_and_the_order_is_paid_receipted_and_not_the_clerks(): void
    {
        $clerk = $this->worker('payment_clerk');

        $this->actingAs($clerk)
            ->get(route('worker.terminal', $this->event->id))
            ->assertOk()
            ->assertSee('Walk-up Box Office &amp; Kitchen POS', false)
            ->assertSee('General Admission');

        $this->actingAs($clerk)
            ->post(route('worker.walk-up', $this->event->id), [
                'customer_name' => 'Rory Walkup',
                'customer_phone' => '+1 876 555 0199',
                'items' => [['id' => 'ga', 'quantity' => 2]],
                'amount_tendered' => '60.00',
            ])
            ->assertRedirect(route('worker.terminal', $this->event->id).'#walk-up-pos')
            ->assertSessionHas('pos_sale', fn (array $sale) => $sale['change'] === '$10.00' && $sale['tickets'] === 2);

        $order = Order::withoutGlobalScopes()->where('event_id', $this->event->id)->sole();
        $this->assertSame('paid', $order->status);
        $this->assertNull($order->user_id);
        $this->assertSame(5000, (int) $order->amount_paid_minor);
        $this->assertSame(2, Ticket::withoutGlobalScopes()->where('order_id', $order->id)->count());
        $this->assertSame(1, CashPayment::withoutGlobalScopes()->where('order_id', $order->id)->count());
    }

    public function test_short_cash_or_a_sold_out_tier_makes_no_sale_at_all(): void
    {
        $clerk = $this->worker('payment_clerk');

        $this->actingAs($clerk)
            ->post(route('worker.walk-up', $this->event->id), [
                'customer_name' => 'Short Changed',
                'customer_phone' => '8765550111',
                'items' => [['id' => 'ga', 'quantity' => 1], ['id' => $this->patty->id, 'quantity' => 1]],
                'amount_tendered' => '20',
            ])
            ->assertSessionHas('pos_error');

        $this->actingAs($clerk)
            ->post(route('worker.walk-up', $this->event->id), [
                'customer_name' => 'Too Many',
                'customer_phone' => '8765550112',
                'items' => [['id' => 'ga', 'quantity' => 3]],
            ])
            ->assertSessionHas('pos_error');

        $this->assertSame(0, Order::withoutGlobalScopes()->where('event_id', $this->event->id)->count());
        $this->assertSame(0, CashPayment::withoutGlobalScopes()->count());
        $this->assertSame(50, (int) $this->patty->fresh()->available_stock);
    }

    public function test_kitchen_pos_sells_food_and_a_worker_without_cash_permission_cannot_sell(): void
    {
        $clerk = $this->worker('payment_clerk');

        $this->actingAs($clerk)
            ->post(route('worker.walk-up', $this->event->id), [
                'customer_name' => 'Hungry Guest',
                'customer_phone' => '8765550123',
                'items' => [['id' => $this->patty->id, 'quantity' => 3]],
            ])
            ->assertSessionHas('pos_sale');
        $this->assertSame(47, (int) $this->patty->fresh()->available_stock);

        $checker = $this->worker('ticket_checker');
        $this->actingAs($checker)
            ->post(route('worker.walk-up', $this->event->id), [
                'customer_name' => 'Nope',
                'customer_phone' => '8765550124',
                'items' => [['id' => $this->patty->id, 'quantity' => 1]],
            ])
            ->assertForbidden();
    }
}
