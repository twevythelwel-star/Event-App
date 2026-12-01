<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\HostPaymentPolicy;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organizer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckoutSelectedItemThumbnailsTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private Event $event;

    private MenuItem $picturedDish;

    private MenuItem $unpicturedDrink;

    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizer = Organizer::create(['name' => 'Thumb Org', 'slug' => 'thumb-org']);
        $this->event = Event::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'slug' => 'thumb-night',
            'title' => 'Harbour Feast Night',
            'date_str' => 'Saturday, December 12, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'currency' => 'USD',
            'venue_name' => 'Harbour Pier',
            'venue_address' => 'Miami, FL',
            'organizer_name' => 'Thumb Org',
            'organizer_phone' => '+13055550100',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
            'is_ordering_open' => true,
            'ticket_tiers' => [
                ['id' => 'tier-ga', 'name' => 'General Admission', 'price_usd' => 25, 'quantity_available' => 50, 'max_per_order' => 6],
            ],
        ]);

        $this->picturedDish = MenuItem::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'event_id' => $this->event->id,
            'name' => 'Jerk Chicken Plate',
            'category' => 'Mains',
            'pricing_type' => 'fixed',
            'price_usd' => 16,
            'image_url' => '/images/jerk_chicken.jpg',
            'image_moderation_status' => 'approved',
            'available_stock' => 25,
            'is_active' => true,
        ]);

        $this->unpicturedDrink = MenuItem::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'event_id' => $this->event->id,
            'name' => 'House Sorrel Cooler',
            'category' => 'Drinks',
            'pricing_type' => 'fixed',
            'price_usd' => 6,
            'image_url' => null,
            'available_stock' => 25,
            'is_active' => true,
        ]);

        HostPaymentPolicy::create([
            'organizer_id' => $this->organizer->id,
            'enable_cash' => true,
        ]);

        $this->buyer = User::create([
            'name' => 'Thumb Buyer',
            'email' => 'thumb-buyer@example.test',
            'phone' => '+13055550199',
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);
    }

    public function test_account_checkout_steps_and_review_render_selected_item_thumbnails_and_honest_fallbacks(): void
    {
        $ticketsHtml = $this->actingAs($this->buyer)
            ->get(route('checkout.tickets', $this->event))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-selected-tickets-strip', $ticketsHtml);
        $this->assertStringContainsString('data-ticket-tier-row', $ticketsHtml);

        $this->actingAs($this->buyer)
            ->post(route('checkout.tickets.save', $this->event), ['tiers' => ['tier-ga' => 2]])
            ->assertRedirect(route('checkout.food', $this->event));

        $foodHtml = $this->actingAs($this->buyer)
            ->get(route('checkout.food', $this->event))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-thumb-url="/images/optimized/jerk_chicken-small.webp"', $foodHtml);
        $this->assertStringContainsString('data-summary-icon-templates', $foodHtml);

        $this->actingAs($this->buyer)
            ->post(route('checkout.food.save', $this->event), [
                'items' => [
                    $this->picturedDish->id => ['quantity' => 1],
                    $this->unpicturedDrink->id => ['quantity' => 2],
                ],
            ])
            ->assertRedirect(route('checkout.review', $this->event));

        $reviewHtml = $this->actingAs($this->buyer)
            ->get(route('checkout.review', $this->event))
            ->assertOk()
            ->assertSee('2 × General Admission')
            ->assertSee('1 × Jerk Chicken Plate')
            ->assertSee('2 × House Sorrel Cooler')
            ->getContent();

        $this->assertStringContainsString('eb-price-row--with-media', $reviewHtml);
        $this->assertStringContainsString('/images/optimized/jerk_chicken-small.webp', $reviewHtml);
        $this->assertStringContainsString('eb-checkout-item-icon', $reviewHtml);
    }

    public function test_guest_checkout_and_card_pay_show_selected_item_thumbnails_without_component_duplicates(): void
    {
        $guestFormHtml = $this->get(route('guest.checkout.show', $this->event))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-guest-selected-strip', $guestFormHtml);
        $this->assertStringContainsString('data-thumb-url="/images/optimized/jerk_chicken-small.webp"', $guestFormHtml);

        $this->post(route('guest.checkout.save', $this->event), [
            'tiers' => ['tier-ga' => 1],
            'items' => [$this->picturedDish->id => 2],
            'guest_name' => 'Guest Diner',
            'guest_email' => 'diner@example.test',
            'guest_phone' => '+13055550177',
            'method' => 'cash',
        ])->assertRedirect(route('guest.checkout.review', $this->event));

        $guestReviewHtml = $this->get(route('guest.checkout.review', $this->event))
            ->assertOk()
            ->assertSee('1 × General Admission')
            ->assertSee('2 × Jerk Chicken Plate')
            ->getContent();

        $this->assertStringContainsString('/images/optimized/jerk_chicken-small.webp', $guestReviewHtml);

        // Card-pay view shows top-level order items with thumbnails while hiding package sub-components.
        $order = Order::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'event_id' => $this->event->id,
            'user_id' => $this->buyer->id,
            'order_number' => 'EB-THUMB-01',
            'ticket_code' => 'TKT-THUMB-01',
            'secure_ticket_token' => hash('sha256', 'thumb-token-01'),
            'customer_name' => $this->buyer->name,
            'customer_email' => $this->buyer->email,
            'customer_phone' => $this->buyer->phone,
            'currency' => 'USD',
            'subtotal_minor' => 4100,
            'total_minor' => 4100,
            'amount_paid_minor' => 0,
            'method' => 'card',
            'status' => 'pending_payment',
        ]);

        OrderItem::create([
            'order_id' => $order->id,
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
            'order_id' => $order->id,
            'menu_item_id' => $this->unpicturedDrink->id,
            'name' => 'Hidden Package Component',
            'category' => 'Drinks',
            'pricing_type' => 'fixed',
            'base_price' => 0.00,
            'unit_price_minor' => 0,
            'line_total_minor' => 0,
            'currency' => 'USD',
            'quantity' => 1,
            'line_type' => OrderItem::COMPONENT,
        ]);

        $order->load(['items.menuItem' => fn ($q) => $q->withoutGlobalScopes()]);

        $cardHtml = view('checkout.card-pay', [
            'order' => $order,
            'event' => $this->event,
            'clientSecret' => 'pi_test_secret_123',
            'publishableKey' => 'pk_test_123',
            'statusUrl' => '/status',
            'returnUrl' => '/return',
        ])->render();

        $this->assertStringContainsString('Selected items', $cardHtml);
        $this->assertStringContainsString('1 &times; Jerk Chicken Plate', $cardHtml);
        $this->assertStringContainsString('/images/optimized/jerk_chicken-small.webp', $cardHtml);
        $this->assertStringNotContainsString('Hidden Package Component', $cardHtml);
    }
}
