<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\OrderStatusUpdated;
use App\Models\Event;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\RefundRequest;
use App\Models\Ticket;
use App\Models\TicketResaleListing;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Services\Checkout\TicketPricing;
use App\Services\Checkout\WaitlistService;
use App\Services\OrderPlacementService;
use App\Services\TicketIssuanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Official face-value resale: a sold-out event's ticket holder hands one ticket to the next person on the waitlist
 * at the price they paid. The seat is never counted or sold twice, the listed ticket admits nobody, and the seller's
 * refund is requested once the buyer pays.
 */
class TicketResaleTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private User $seller;

    private Order $sellerOrder;

    protected function setUp(): void
    {
        parent::setUp();

        $organizer = Organizer::create(['name' => 'Resale Org', 'slug' => 'resale-org', 'status' => 'active']);
        $this->event = Event::allTenants()->create([
            'organizer_id' => $organizer->id,
            'slug' => 'sold-out-night',
            'title' => 'Sold Out Night',
            'date_str' => 'Saturday, December 19, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'starts_at' => now()->addDays(10)->setTime(18, 0),
            'ends_at' => now()->addDays(10)->setTime(23, 0),
            'venue_name' => 'Pier',
            'venue_address' => 'Kingston',
            'organizer_name' => 'Resale Org',
            'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addDays(9),
            'currency' => 'USD',
            'status' => 'published',
            'is_ordering_open' => true,
            'waitlist_enabled' => true,
            'ticket_tiers' => [
                ['id' => 'ga', 'name' => 'General Admission', 'price_usd' => 25, 'quantity_available' => 1, 'max_per_order' => 4],
            ],
        ]);

        $this->seller = User::factory()->create(['status' => 'active']);
        $this->sellerOrder = $this->buy($this->seller);
        $this->assertSame(0, $this->stock(), 'the event is sold out');
    }

    private function buy(User $buyer): Order
    {
        $placed = app(OrderPlacementService::class)->placeOrder($this->event->fresh(), [
            'customer_name' => $buyer->name, 'customer_phone' => '+1 876 555 0100', 'method' => 'cash',
            'items' => [['menu_item_id' => 'ga', 'quantity' => 1]],
        ], $buyer);
        $this->assertTrue($placed['success'], (string) ($placed['error'] ?? ''));

        return $placed['order'];
    }

    private function markPaid(Order $order): void
    {
        $previous = $order->status;
        $order->forceFill(['status' => 'paid', 'amount_paid_minor' => $order->total_minor])->save();
        event(new OrderStatusUpdated($order, $previous));
    }

    private function stock(): int
    {
        return (int) $this->event->fresh()->ticket_tiers[0]['quantity_available'];
    }

    private function sellerTicket(): Ticket
    {
        return Ticket::withoutGlobalScopes()->where('order_id', $this->sellerOrder->id)->sole();
    }

    public function test_a_listed_ticket_goes_to_the_waitlist_at_face_value_and_the_seller_is_refunded_once_the_buyer_pays(): void
    {
        $this->markPaid($this->sellerOrder);
        $fan = User::factory()->create(['status' => 'active']);
        app(WaitlistService::class)->join($fan, $this->event->fresh(), 'ga', 1);

        $this->actingAs($this->seller)->post(route('resale.store', $this->sellerTicket()->id))->assertSessionHas('success');

        $listing = TicketResaleListing::sole();
        $this->assertSame(TicketResaleListing::OFFERED, $listing->status);
        $this->assertSame(2500, $listing->face_value_minor);
        $this->assertSame('offered', WaitlistEntry::sole()->status);
        // The listed ticket admits nobody while it is for sale.
        $this->assertSame(0, app(TicketIssuanceService::class)->outstandingCount($this->sellerOrder->fresh()));

        // Only the waitlisted fan can take the seat; the general public still sees it sold out.
        $stranger = User::factory()->create(['status' => 'active']);
        $blocked = app(OrderPlacementService::class)->placeOrder($this->event->fresh(), [
            'customer_name' => 'Stranger', 'customer_phone' => '+1 876 555 0101', 'method' => 'cash',
            'items' => [['menu_item_id' => 'ga', 'quantity' => 1]],
        ], $stranger);
        $this->assertFalse($blocked['success']);

        $fanOrder = $this->buy($fan);
        $this->assertSame(TicketResaleListing::PENDING, $listing->fresh()->status);
        $this->markPaid($fanOrder);

        $listing->refresh();
        $this->assertSame(TicketResaleListing::SOLD, $listing->status);
        $this->assertSame($fanOrder->id, $listing->buyer_order_id);
        $refund = RefundRequest::sole();
        $this->assertSame($this->sellerOrder->id, $refund->order_id);
        $this->assertSame(2500, (int) $refund->amount_minor);

        // One seat, counted once: the fan holds it, the event is still exactly sold out.
        $this->assertSame(1, TicketPricing::soldByTier($this->event)['ga']);
        $this->assertSame(0, $this->stock());
    }

    public function test_a_lapsed_offer_returns_the_seat_to_the_seller_who_can_take_the_listing_back(): void
    {
        $this->markPaid($this->sellerOrder);
        $fan = User::factory()->create(['status' => 'active']);
        app(WaitlistService::class)->join($fan, $this->event->fresh(), 'ga', 1);
        $this->actingAs($this->seller)->post(route('resale.store', $this->sellerTicket()->id));
        $this->assertSame(1, $this->stock());

        $this->travel(WaitlistService::offerMinutes() + 1)->minutes();
        app(WaitlistService::class)->offerFreedTickets($this->event->fresh());

        $listing = TicketResaleListing::sole();
        $this->assertSame(TicketResaleListing::LISTED, $listing->status);
        $this->assertSame(0, $this->stock());
        $this->assertSame(1, TicketPricing::soldByTier($this->event)['ga']);

        $this->actingAs($this->seller)->delete(route('resale.destroy', $listing->id))->assertSessionHas('success');
        $this->assertSame(TicketResaleListing::CANCELLED, $listing->fresh()->status);
        $this->assertSame(1, app(TicketIssuanceService::class)->outstandingCount($this->sellerOrder->fresh()));
    }

    public function test_only_the_buyer_of_a_paid_ticket_can_list_it(): void
    {
        $other = User::factory()->create(['status' => 'active']);

        // Unpaid order: not yet resellable.
        $this->actingAs($this->seller)->post(route('resale.store', $this->sellerTicket()->id))
            ->assertSessionHas('error', 'Only paid, valid tickets can be resold.');

        $this->markPaid($this->sellerOrder);
        $this->actingAs($other)->post(route('resale.store', $this->sellerTicket()->id))
            ->assertSessionHas('error', 'Only the buyer of this ticket can resell it.');

        $this->assertSame(0, TicketResaleListing::count());
    }
}
