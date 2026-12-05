<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organizer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WalletStackProfileTicketsTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private Event $eventOne;

    private Event $eventTwo;

    private MenuItem $picturedDish;

    private MenuItem $unpicturedDrink;

    private User $attendee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizer = Organizer::create(['name' => 'Stack Org', 'slug' => 'stack-org']);

        $this->eventOne = Event::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'slug' => 'stack-fest-1',
            'title' => 'Sunset Reggae & Jerk Fest',
            'category' => 'Music and Nightlife',
            'date_str' => 'Saturday, December 19, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'event_date_iso' => now()->addDays(14)->toDateString(),
            'currency' => 'USD',
            'venue_name' => 'Bayfront Park',
            'venue_address' => 'Miami, FL',
            'city' => 'Miami',
            'organizer_name' => 'Stack Org',
            'organizer_phone' => '+13055550111',
            'advance_order_deadline' => now()->addDays(10),
            'status' => 'published',
            'is_ordering_open' => true,
            'ticket_tiers' => [
                ['id' => 'vip', 'name' => 'VIP Pass', 'price_usd' => 45, 'quantity_available' => 50],
            ],
        ]);

        $this->eventTwo = Event::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'slug' => 'stack-fest-2',
            'title' => 'Island Food & Culture Fair',
            'category' => 'Food Festival',
            'date_str' => 'Sunday, December 27, 2026',
            'time_str' => '1:00 PM - 8:00 PM',
            'event_date_iso' => now()->addDays(22)->toDateString(),
            'currency' => 'USD',
            'venue_name' => 'Miramar Regional Park',
            'venue_address' => 'Miramar, FL',
            'city' => 'Miramar',
            'organizer_name' => 'Stack Org',
            'organizer_phone' => '+13055550112',
            'advance_order_deadline' => now()->addDays(18),
            'status' => 'published',
            'is_ordering_open' => true,
            'ticket_tiers' => [
                ['id' => 'ga', 'name' => 'General Entry', 'price_usd' => 20, 'quantity_available' => 100],
            ],
        ]);

        $this->picturedDish = MenuItem::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'event_id' => $this->eventOne->id,
            'name' => 'Jerk Chicken Plate',
            'category' => 'Mains',
            'pricing_type' => 'fixed',
            'price_usd' => 16,
            'image_url' => '/images/jerk_chicken.jpg',
            'image_moderation_status' => 'approved',
            'available_stock' => 40,
            'is_active' => true,
        ]);

        $this->unpicturedDrink = MenuItem::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'event_id' => $this->eventTwo->id,
            'name' => 'Sorrel Fizz',
            'category' => 'Drinks',
            'pricing_type' => 'fixed',
            'price_usd' => 6,
            'image_url' => null,
            'available_stock' => 40,
            'is_active' => true,
        ]);

        $this->attendee = User::create([
            'name' => 'Wallet Attendee',
            'email' => 'wallet-attendee@example.test',
            'phone' => '+13055550188',
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);
    }

    /** @return array{0: Order, 1: Order} */
    private function seedTwoPurchasedPasses(): array
    {
        $orderOne = Order::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'event_id' => $this->eventOne->id,
            'user_id' => $this->attendee->id,
            'order_number' => 'EB-STACK-01',
            'ticket_code' => 'TKT-STACK-01',
            'secure_ticket_token' => Order::generateSecureTicketToken(),
            'customer_name' => $this->attendee->name,
            'email' => $this->attendee->email,
            'customer_phone' => $this->attendee->phone,
            'currency' => 'USD',
            'subtotal_minor' => 6100,
            'total_minor' => 6100,
            'amount_paid_minor' => 6100,
            'method' => 'card',
            'status' => 'paid',
            'pickup_number' => 'A-12',
        ]);

        OrderItem::create([
            'order_id' => $orderOne->id,
            'ticket_tier_id' => 'vip',
            'name' => 'VIP Pass',
            'category' => 'Tickets',
            'pricing_type' => 'fixed',
            'base_price' => 45.00,
            'unit_price_minor' => 4500,
            'line_total_minor' => 4500,
            'currency' => 'USD',
            'quantity' => 1,
            'line_type' => OrderItem::TICKET,
        ]);

        OrderItem::create([
            'order_id' => $orderOne->id,
            'menu_item_id' => $this->picturedDish->id,
            'name' => 'Jerk Chicken Plate',
            'category' => 'Mains',
            'pricing_type' => 'fixed',
            'base_price' => 16.00,
            'unit_price_minor' => 1600,
            'line_total_minor' => 1600,
            'currency' => 'USD',
            'quantity' => 1,
            'line_type' => OrderItem::ITEM,
        ]);

        OrderItem::create([
            'order_id' => $orderOne->id,
            'menu_item_id' => $this->unpicturedDrink->id,
            'name' => 'Internal Package Sub-Item',
            'category' => 'Drinks',
            'pricing_type' => 'fixed',
            'base_price' => 0.00,
            'unit_price_minor' => 0,
            'line_total_minor' => 0,
            'currency' => 'USD',
            'quantity' => 1,
            'line_type' => OrderItem::COMPONENT,
        ]);

        $orderTwo = Order::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'event_id' => $this->eventTwo->id,
            'user_id' => $this->attendee->id,
            'order_number' => 'EB-STACK-02',
            'ticket_code' => 'TKT-STACK-02',
            'secure_ticket_token' => Order::generateSecureTicketToken(),
            'customer_name' => $this->attendee->name,
            'email' => $this->attendee->email,
            'customer_phone' => $this->attendee->phone,
            'currency' => 'USD',
            'subtotal_minor' => 2600,
            'total_minor' => 2600,
            'amount_paid_minor' => 0,
            'method' => 'cash',
            'status' => 'pending_payment',
        ]);

        OrderItem::create([
            'order_id' => $orderTwo->id,
            'ticket_tier_id' => 'ga',
            'name' => 'General Entry',
            'category' => 'Tickets',
            'pricing_type' => 'fixed',
            'base_price' => 20.00,
            'unit_price_minor' => 2000,
            'line_total_minor' => 2000,
            'currency' => 'USD',
            'quantity' => 1,
            'line_type' => OrderItem::TICKET,
        ]);

        OrderItem::create([
            'order_id' => $orderTwo->id,
            'menu_item_id' => $this->unpicturedDrink->id,
            'name' => 'Sorrel Fizz',
            'category' => 'Drinks',
            'pricing_type' => 'fixed',
            'base_price' => 6.00,
            'unit_price_minor' => 600,
            'line_total_minor' => 600,
            'currency' => 'USD',
            'quantity' => 1,
            'line_type' => OrderItem::ITEM,
        ]);

        return [$orderOne, $orderTwo];
    }

    public function test_attendee_dashboard_my_tickets_and_wallet_render_wallet_stack_with_purchased_item_thumbnails(): void
    {
        [$orderOne, $orderTwo] = $this->seedTwoPurchasedPasses();

        foreach ([route('settings.show'), route('attendee.dashboard'), route('tickets.collection'), route('wallet.index')] as $profileUrl) {
            $html = $this->actingAs($this->attendee)
                ->get($profileUrl)
                ->assertOk()
                ->assertSee('Sunset Reggae & Jerk Fest')
                ->assertSee('Island Food & Culture Fair')
                ->assertSee('1 &times; VIP Pass', false)
                ->assertSee('1 &times; Jerk Chicken Plate', false)
                ->assertDontSee('data-qr-type="admission"', false)
                ->getContent();

            $stackPos = strpos($html, 'data-wallet-stack');
            $this->assertNotFalse($stackPos, $profileUrl);
            $nextSectionPos = strpos($html, '</section>', $stackPos);
            $stackHtml = substr($html, $stackPos, $nextSectionPos !== false ? ($nextSectionPos - $stackPos) : null);
            $this->assertStringNotContainsString('Internal Package Sub-Item', $stackHtml, "{$profileUrl} wallet stack omits unpriced package components");
            $this->assertStringContainsString('data-wallet-layout-btn="stack"', $html, $profileUrl);
            $this->assertStringContainsString('data-wallet-layout-btn="grid"', $html, $profileUrl);
            $this->assertStringContainsString('data-wallet-pass-toggle', $html, $profileUrl);
            $this->assertStringContainsString('/images/optimized/jerk_chicken-small.webp', $html, $profileUrl);
            $this->assertStringContainsString('js/wallet-stack.js?v=', $html, $profileUrl);
            $this->assertStringNotContainsString((string) $orderOne->secure_ticket_token, $html, $profileUrl);
            $this->assertStringNotContainsString((string) $orderTwo->secure_ticket_token, $html, $profileUrl);
        }

        // On /attendee/dashboard, bought passes sit above the Discover catalog section.
        $dashHtml = $this->actingAs($this->attendee)->get(route('attendee.dashboard'))->assertOk()->getContent();
        $this->assertLessThan(strpos($dashHtml, 'id="discover"'), strpos($dashHtml, 'id="passes"'));

        // On the full ticket page, purchased items also render their thumbnails inside the price summary.
        $ticketHtml = $this->actingAs($this->attendee)->get(route('tickets.show', $orderOne))->assertOk()->getContent();
        $this->assertStringContainsString('/images/optimized/jerk_chicken-small.webp', $ticketHtml);
        $this->assertStringContainsString('eb-price-row--with-media', $ticketHtml);
    }
}
