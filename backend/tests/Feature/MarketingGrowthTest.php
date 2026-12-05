<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\HostPaymentPolicy;
use App\Models\NotificationLog;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\TicketHold;
use App\Models\User;
use App\Notifications\AbandonedCheckoutNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Marketing & engagement: UTM attribution, FAQs, contact-organizer inquiries,
 * attendee counts and abandoned-checkout reminders.
 */
class MarketingGrowthTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizer = Organizer::create(['name' => 'Growth Org', 'slug' => 'growth-org', 'status' => 'active']);
        $this->event = Event::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'slug' => 'growth-night',
            'title' => 'Growth Night',
            'date_str' => 'Saturday, December 5, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'currency' => 'JMD',
            'venue_name' => 'Pier',
            'venue_address' => 'Kingston',
            'organizer_name' => 'Growth Org',
            'organizer_phone' => '+18765550000',
            'organizer_email' => 'host@growth.test',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
            'visibility' => 'public',
            'is_ordering_open' => true,
            'packaging_fee_jmd' => 0,
            'ticket_tiers' => [
                ['id' => 'tier-ga', 'name' => 'GA', 'price_jmd' => 2000, 'quantity_available' => 50, 'max_per_order' => 4],
            ],
            'faqs' => [
                ['question' => 'Is there parking?', 'answer' => 'Yes, lots nearby.'],
            ],
        ]);
        HostPaymentPolicy::create(['organizer_id' => $this->organizer->id, 'enable_cash' => true]);
    }

    private function enableBankTransfer(): void
    {
        HostPaymentPolicy::where('organizer_id', $this->organizer->id)
            ->update(['enable_bank' => true, 'bank_transfer_instructions' => 'NCB account 123, reference your order number.',
                'require_transfer_reference' => false, 'require_sender_name' => false]);
    }

    private function fillGuestCart(string $method = 'cash'): void
    {
        $this->post(route('guest.checkout.save', $this->event), [
            'tiers' => ['tier-ga' => 1],
            'items' => [],
            'guest_name' => 'Guest Buyer',
            'guest_email' => 'guest@example.test',
            'guest_phone' => '+18765550999',
            'method' => $method,
        ])->assertRedirect(route('guest.checkout.review', $this->event));
    }

    public function test_utm_params_are_remembered_and_stamped_on_the_order(): void
    {
        // Landing with campaign params stores first-touch attribution in session.
        $this->get('/?utm_source=newsletter&utm_medium=email&utm_campaign=dec_launch');
        $this->assertSame('newsletter', session('checkout.attribution.utm_source'));

        $this->fillGuestCart();
        $this->post(route('guest.checkout.place', $this->event), ['quoted_total_minor' => 200000]);

        $order = Order::allTenants()->sole();
        $this->assertSame('newsletter', $order->utm_source);
        $this->assertSame('email', $order->utm_medium);
        $this->assertSame('dec_launch', $order->utm_campaign);
    }

    public function test_external_referrer_is_captured_once(): void
    {
        $this->withHeader('referer', 'https://instagram.com/p/abc')
            ->get('/events/'.$this->event->id);
        $this->assertSame('instagram.com', session('checkout.attribution.referrer_host'));

        // Same-site navigation does not create attribution.
        $this->flushSession();
        $this->withHeader('referer', 'http://localhost/events/other')
            ->get('/events/'.$this->event->id);
        $this->assertNull(session('checkout.attribution'));
    }

    public function test_event_page_shows_faqs_and_inquiry_form(): void
    {
        $this->get('/events/'.$this->event->id)->assertOk()
            ->assertSee('Frequently asked questions')
            ->assertSee('Is there parking?')
            ->assertSee('Yes, lots nearby.')
            ->assertSee('Ask the organizer');
    }

    public function test_inquiry_is_stored_and_relayed(): void
    {
        $this->post(route('events.inquiries.store', $this->event), [
            'sender_name' => 'Curious Fan',
            'sender_email' => 'fan@example.test',
            'subject' => 'Group rate?',
            'message' => 'Do you offer group discounts for 10+?',
        ])->assertRedirect();

        $this->assertDatabaseHas('event_inquiries', [
            'event_id' => $this->event->id,
            'sender_email' => 'fan@example.test',
            'subject' => 'Group rate?',
        ]);
    }

    public function test_attendee_count_shows_only_for_settled_orders_when_enabled(): void
    {
        // No tickets yet: nothing shown.
        $this->get('/events/'.$this->event->id)->assertDontSeeText('people going');

        // Unpaid cash order: tickets exist but the order is not settled.
        $this->fillGuestCart();
        $this->post(route('guest.checkout.place', $this->event), ['quoted_total_minor' => 200000]);
        $order = Order::allTenants()->sole();
        $this->assertSame(1, $order->tickets()->count());
        $this->get('/events/'.$this->event->id)->assertDontSeeText('person going')->assertDontSeeText('people going');

        // Once settled, the ticket counts toward "going".
        $order->forceFill(['status' => 'paid'])->save();
        $this->get('/events/'.$this->event->id)->assertSeeText('1 person going');

        // Host disables the count.
        $this->event->forceFill(['show_attendee_count' => false])->save();
        $this->get('/events/'.$this->event->id)->assertDontSeeText('person going')->assertDontSeeText('people going');
    }

    public function test_checkout_reminder_is_sent_once_for_stale_unpaid_orders(): void
    {
        $this->enableBankTransfer();
        $this->fillGuestCart('bank');
        $this->post(route('guest.checkout.place', $this->event), ['quoted_total_minor' => 200000]);
        $order = Order::allTenants()->sole();
        $order->forceFill(['created_at' => now()->subMinutes(6)])->save();

        $this->artisan('orders:send-checkout-reminders')->assertSuccessful();

        $this->assertNotNull($order->fresh()->hold_reminder_sent_at);
        $this->assertDatabaseHas('notification_logs', [
            'order_id' => $order->id,
            'trigger' => 'checkout_reminder',
        ]);

        // Second run: no duplicate reminder.
        $before = NotificationLog::where('trigger', 'checkout_reminder')->count();
        $this->artisan('orders:send-checkout-reminders')->assertSuccessful();
        $this->assertSame($before, NotificationLog::where('trigger', 'checkout_reminder')->count());
    }

    public function test_checkout_reminder_goes_out_before_the_reservation_lapses_and_skips_submitted_payments(): void
    {
        $this->enableBankTransfer();
        $this->fillGuestCart('bank');
        $this->post(route('guest.checkout.place', $this->event), ['quoted_total_minor' => 200000]);
        $order = Order::allTenants()->sole();
        // Placed six minutes ago with the default reservation still open.
        $order->forceFill(['created_at' => now()->subMinutes(6), 'reservation_expires_at' => now()->addMinutes(9)])->save();

        // The buyer already sent payment: nothing for them to do, so no reminder.
        $order->forceFill(['status' => 'payment_submitted'])->save();
        $this->artisan('orders:send-checkout-reminders')->assertSuccessful();
        $this->assertNull($order->fresh()->hold_reminder_sent_at);

        $order->forceFill(['status' => 'awaiting_payment'])->save();
        $this->artisan('orders:send-checkout-reminders')->assertSuccessful();
        $this->assertNotNull($order->fresh()->hold_reminder_sent_at);
        $this->assertDatabaseHas('notification_logs', ['order_id' => $order->id, 'trigger' => 'checkout_reminder']);
    }

    public function test_abandoned_cart_gets_one_recovery_email_unless_the_buyer_ordered(): void
    {
        Notification::fake();
        $this->event->forceFill(['date_str' => now()->addWeek()->format('l, F j, Y'), 'event_date_iso' => now()->addWeek()->toDateString()])->save();
        $abandoner = User::create(['name' => 'Cart Leaver', 'email' => 'leaver@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        $buyer = User::create(['name' => 'Cart Buyer', 'email' => 'buyer@example.test', 'password' => bcrypt('password'), 'status' => 'active']);

        foreach ([$abandoner, $buyer] as $user) {
            $hold = TicketHold::create([
                'event_id' => $this->event->id, 'ticket_tier_id' => 'tier-ga', 'quantity' => 2,
                'user_id' => $user->id, 'source' => 'checkout', 'expires_at' => now()->subMinutes(20),
            ]);
            $hold->forceFill(['created_at' => now()->subMinutes(30)])->save();
        }
        Order::allTenants()->create([
            'organizer_id' => $this->organizer->id, 'event_id' => $this->event->id, 'user_id' => $buyer->id,
            'ticket_code' => 'GRW-BUY1', 'order_number' => 'ORD-GRW-BUY1', 'customer_name' => 'Cart Buyer',
            'customer_phone' => '+18765550101', 'method' => 'cash', 'subtotal' => 4000, 'total_amount' => 4000,
            'currency' => 'JMD', 'status' => 'paid', 'secure_ticket_token' => Order::generateSecureTicketToken(),
        ]);

        $this->artisan('orders:send-checkout-reminders')->assertSuccessful();
        $this->artisan('orders:send-checkout-reminders')->assertSuccessful();

        Notification::assertSentToTimes($abandoner, AbandonedCheckoutNotification::class, 1);
        Notification::assertNotSentTo($buyer, AbandonedCheckoutNotification::class);
    }
}
