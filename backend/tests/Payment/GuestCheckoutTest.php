<?php

namespace Tests\Payment;

use App\Models\Event;
use App\Models\HostPaymentPolicy;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\GuestOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Guest checkout: order tickets and food without an account, track the order
 * through the private emailed link, and merge the order when they register later.
 */
class GuestCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private Event $event;

    private MenuItem $dish;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizer = Organizer::create(['name' => 'Guest Org', 'slug' => 'guest-org']);
        $this->event = Event::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'slug' => 'guest-night',
            'title' => 'Guest Night',
            'date_str' => 'Saturday, December 5, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'currency' => 'JMD',
            'venue_name' => 'Montego Bay Pier',
            'venue_address' => 'Montego Bay',
            'organizer_name' => 'Guest Org',
            'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
            'is_ordering_open' => true,
            'packaging_fee_jmd' => 100,
            'ticket_tiers' => [
                ['id' => 'tier-ga', 'name' => 'General Admission', 'price_jmd' => 2000, 'quantity_available' => 50, 'max_per_order' => 4],
            ],
        ]);
        $this->dish = MenuItem::allTenants()->create([
            'organizer_id' => $this->organizer->id, 'event_id' => $this->event->id, 'name' => 'Escovitch Fish',
            'category' => 'Mains', 'pricing_type' => 'fixed', 'price_usd' => 10, 'price_jmd' => 1500,
            'available_stock' => 10, 'is_active' => true,
        ]);
        // A dish guests cannot order (custom choices need the signed-in menu flow).
        MenuItem::allTenants()->create([
            'organizer_id' => $this->organizer->id, 'event_id' => $this->event->id, 'name' => 'Build Your Plate',
            'category' => 'Mains', 'pricing_type' => 'customizable', 'price_jmd' => 1200,
            'is_active' => true,
            'custom_option_groups' => [['id' => 'size', 'title' => 'Size', 'choices' => [['label' => 'Regular', 'extraPriceJMD' => 0]]]],
        ]);
        HostPaymentPolicy::create([
            'organizer_id' => $this->organizer->id,
            'enable_cash' => true,
            'bank_transfer_instructions' => "Bank: Example Bank\nAccount: 000-000",
        ]);
    }

    private function guestPayload(array $overrides = []): array
    {
        return array_merge([
            'tiers' => ['tier-ga' => 2],
            'items' => [$this->dish->id => 1],
            'guest_name' => 'Guest Buyer',
            'guest_email' => 'guest@example.test',
            'guest_phone' => '+18765550999',
            'method' => 'cash',
        ], $overrides);
    }

    /** Walk the flow up to (but not including) placing the order. */
    private function fillGuestCart(): void
    {
        $this->post(route('guest.checkout.save', $this->event), $this->guestPayload())
            ->assertRedirect(route('guest.checkout.review', $this->event));
    }

    public function test_guest_checkout_page_is_public_and_shows_only_guest_items(): void
    {
        $this->get(route('guest.checkout.show', $this->event))->assertOk()
            ->assertSee('Guest checkout')
            ->assertSee('General Admission')
            ->assertSee('Escovitch Fish')
            ->assertDontSee('Build Your Plate');
    }

    public function test_signed_in_users_are_sent_to_the_account_checkout(): void
    {
        $user = User::create(['name' => 'Member', 'email' => 'member@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        $this->actingAs($user)->get(route('guest.checkout.show', $this->event))
            ->assertRedirect(route('checkout.tickets', $this->event));
    }

    public function test_guest_order_is_placed_without_an_account_and_is_secured_by_token(): void
    {
        $this->fillGuestCart();
        $this->get(route('guest.checkout.review', $this->event))->assertOk()
            ->assertSee('Guest Buyer')->assertSee('guest@example.test');

        // 2 × 2000 + 1500 + 100 packaging = J$5,600.00 → 560000 minor
        $response = $this->post(route('guest.checkout.place', $this->event), ['quoted_total_minor' => 560000]);

        $order = Order::allTenants()->with('items')->sole();
        $this->assertTrue((bool) $order->is_guest_order);
        $this->assertNull($order->user_id);
        $this->assertSame('guest@example.test', $order->guest_email);
        $this->assertSame('Guest Buyer', $order->guest_name);
        $this->assertSame('guest@example.test', $order->email);
        $this->assertNotNull($order->guest_token_hash);
        $this->assertNotNull($order->guest_token_expires_at);
        $this->assertSame('awaiting_payment', $order->status);
        $this->assertSame(2, $order->items->count()); // one ticket line (qty 2) + one food line

        // The redirect carries the one-time raw token; the database only has its hash.
        $location = (string) $response->headers->get('Location');
        $this->assertStringContainsString('/guest/orders/', $location);
        $this->assertMatchesRegularExpression('/gtok_[a-f0-9]{64}/', $location);
        $this->assertSame(hash('sha256', $this->extractToken($location)), $order->guest_token_hash);

        // Tracking page and ticket work with the token; anything else is a plain 404.
        $this->get($location)->assertOk()->assertSee($order->order_number);
        $this->get(route('guest.orders.ticket', ['order' => $order->id, 'token' => $this->extractToken($location)]))->assertOk();
        $this->get(route('guest.orders.show', ['order' => $order->id, 'token' => 'gtok_'.str_repeat('0', 64)]))->assertNotFound();
        $this->get(route('guest.orders.show', ['order' => (string) Str::uuid(), 'token' => $this->extractToken($location)]))->assertNotFound();
    }

    public function test_guest_checkout_requires_valid_details_and_items(): void
    {
        $this->post(route('guest.checkout.save', $this->event), $this->guestPayload([
            'guest_email' => 'not-an-email',
            'tiers' => ['tier-ga' => 0],
            'items' => [],
        ]))->assertSessionHasErrors(['guest_email']);

        $this->post(route('guest.checkout.save', $this->event), $this->guestPayload([
            'tiers' => ['tier-ga' => 0], 'items' => [],
        ]))->assertSessionHas('error');
        $this->assertSame(0, Order::allTenants()->count());
    }

    public function test_price_mismatch_blocks_guest_placement(): void
    {
        $this->fillGuestCart();
        $this->post(route('guest.checkout.place', $this->event), ['quoted_total_minor' => 1])
            ->assertRedirect(route('guest.checkout.review', $this->event));
        $this->assertSame(0, Order::allTenants()->count());
    }

    public function test_guest_can_cancel_an_unpaid_order_and_stock_is_returned(): void
    {
        $this->fillGuestCart();
        $this->post(route('guest.checkout.place', $this->event), ['quoted_total_minor' => 560000]);
        $order = Order::allTenants()->sole();
        $token = $this->tokenFor($order);

        $this->post(route('guest.orders.cancel', ['order' => $order->id, 'token' => $token]))
            ->assertRedirect(route('guest.orders.show', ['order' => $order->id, 'token' => $token]));

        $order->refresh();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame(50, (int) $this->event->fresh()->ticket_tiers[0]['quantity_available']);
        $this->assertSame(10, (int) $this->dish->fresh()->available_stock);
    }

    public function test_guest_orders_merge_into_a_new_account_after_email_verification(): void
    {
        $this->fillGuestCart();
        $this->post(route('guest.checkout.place', $this->event), ['quoted_total_minor' => 560000]);
        $order = Order::allTenants()->sole();
        $this->assertNull($order->user_id);

        $user = User::create(['name' => 'New Member', 'email' => 'GUEST@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        // Unverified accounts must never claim guest orders placed with that email.
        $this->assertSame(0, app(GuestOrderService::class)->mergeForUser($user));
        $this->assertNull($order->fresh()->user_id);

        // Once email ownership is verified, guest orders link automatically.
        $this->actingAs($user)
            ->get(route('verification.verify', ['id' => $user->id, 'hash' => sha1($user->email)]))
            ->assertRedirect(route('attendee.dashboard'));

        $order->refresh();
        $this->assertSame($user->id, $order->user_id);
        $this->assertTrue((bool) $order->is_guest_order); // history preserved
    }

    public function test_guest_token_lookup_rejects_expired_and_non_guest_orders(): void
    {
        $this->fillGuestCart();
        $this->post(route('guest.checkout.place', $this->event), ['quoted_total_minor' => 560000]);
        $order = Order::allTenants()->sole();
        $service = app(GuestOrderService::class);

        // Find the raw token the controller was given is impossible from the DB; mint a fresh one.
        $raw = $service->issueAccessToken($order);
        $this->assertNotNull($service->findForToken((string) $order->id, $raw));

        $order->forceFill(['guest_token_expires_at' => now()->subDay()])->save();
        $this->assertNull($service->findForToken((string) $order->id, $raw));

        $order->forceFill(['is_guest_order' => false])->save();
        $this->assertNull($service->findForToken((string) $order->id, $raw));
    }

    public function test_guest_can_request_a_refund_with_the_tracking_token(): void
    {
        $this->fillGuestCart();
        $this->post(route('guest.checkout.place', $this->event), ['quoted_total_minor' => 560000]);
        $order = Order::allTenants()->sole();
        $order->forceFill(['status' => 'paid', 'amount_paid_minor' => 560000])->save();
        $token = $this->tokenFor($order);

        $this->get(route('guest.orders.refund-request', ['order' => $order->id, 'token' => $token]))
            ->assertOk()->assertSee('Request a refund');

        $this->post(route('guest.orders.refund-request.store', ['order' => $order->id, 'token' => $token]), [
            'reason' => 'Plans changed before the event.',
        ])->assertRedirect(route('guest.orders.refund-request', ['order' => $order->id, 'token' => $token]));

        $request = RefundRequest::where('order_id', $order->id)->sole();
        $this->assertNull($request->user_id);
        $this->assertSame('pending', $request->status);
        $this->assertSame(560000, $request->amount_minor);
    }

    public function test_guest_refund_request_requires_valid_token_and_paid_order(): void
    {
        $this->fillGuestCart();
        $this->post(route('guest.checkout.place', $this->event), ['quoted_total_minor' => 560000]);
        $order = Order::allTenants()->sole();
        $token = $this->tokenFor($order);

        // Unpaid order: the form renders but the service rejects the request.
        $this->get(route('guest.orders.refund-request', ['order' => $order->id, 'token' => $token]))
            ->assertOk()->assertSee('Not eligible');
        $this->post(route('guest.orders.refund-request.store', ['order' => $order->id, 'token' => $token]), [
            'reason' => 'This should not be allowed unpaid.',
        ])->assertSessionHasErrors('refund');
        $this->assertSame(0, RefundRequest::count());

        // Wrong token never reveals anything.
        $this->get(route('guest.orders.refund-request', ['order' => $order->id, 'token' => 'gtok_'.str_repeat('0', 64)]))
            ->assertNotFound();
        $this->post(route('guest.orders.refund-request.store', ['order' => $order->id, 'token' => 'gtok_'.str_repeat('0', 64)]), [
            'reason' => 'Wrong token attempt.',
        ])->assertNotFound();
    }

    private function extractToken(string $url): string
    {
        preg_match('/gtok_[a-f0-9]{64}/', $url, $m);
        $this->assertNotEmpty($m, 'tracking URL should carry the guest token');

        return $m[0];
    }

    private function tokenFor(Order $order): string
    {
        // Tests cannot recover the raw token (only its hash is stored), so issue a fresh one.
        return app(GuestOrderService::class)->issueAccessToken($order);
    }
}
