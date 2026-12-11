<?php

declare(strict_types=1);

namespace Tests\Regression;

use App\Enums\AccountType;
use App\Http\Controllers\NotificationWebhookController;
use App\Models\Event;
use App\Models\EventReview;
use App\Models\EventWorkerAssignment;
use App\Models\HostPaymentPolicy;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\MenuItemIngredient;
use App\Models\NotificationLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organizer;
use App\Models\OrganizerFollow;
use App\Models\OrganizerUser;
use App\Models\SystemPlatformSetting;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserRole;
use App\Notifications\OrganizerEventPublishedNotification;
use App\Services\AccountSettingsService;
use App\Services\AuthenticationService;
use App\Services\Checkout\InventoryReservationExpiryService;
use App\Services\Checkout\TicketTransferService;
use App\Services\OrderPlacementService;
use App\Services\TicketCollectionService;
use App\Services\TicketIssuanceService;
use App\Services\TwoFactorService;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\TestCase;

class Phase0AndPhase1AuditImplementationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
    }

    public function test_public_event_json_and_page_redact_virtual_stream_url_until_ticket_settled(): void
    {
        $host = User::where('email', 'host@islandevents.example')->firstOrFail();
        $attendee = User::where('email', 'attendee@islandevents.example')->firstOrFail();
        $event = Event::allTenants()->findOrFail('evt-kingston-harbour-fry');
        $secretUrl = 'https://zoom.example.test/j/9988776655?pwd=secret';
        $event->forceFill([
            'event_format' => 'hybrid',
            'virtual_url' => $secretUrl,
            'virtual_access_instructions' => 'Use passcode 4422 at the waiting room.',
            'food_permit_number' => 'PRM-SECRET-901',
        ])->save();

        // Anonymous HTML & JSON views never leak the stream URL or internal permit numbers.
        $this->get(route('events.show', $event->id))
            ->assertOk()
            ->assertSee('Hybrid · Venue + Livestream')
            ->assertSee('Joining link unlocked on your ticket after registration')
            ->assertDontSee($secretUrl);

        $jsonShow = $this->getJson(route('events.show', $event->id))->assertOk();
        $this->assertArrayNotHasKey('virtual_url', $jsonShow->json('data.event'));
        $this->assertArrayNotHasKey('food_permit_number', $jsonShow->json('data.event'));

        $catalogJson = $this->getJson('/api/v1/events')->assertOk();
        $this->assertStringNotContainsString($secretUrl, $catalogJson->getContent());

        // Managing host still sees virtual_url when editing/managing.
        $hostShow = $this->actingAs($host)->getJson(route('events.show', $event->id))->assertOk();
        $this->assertSame($secretUrl, $hostShow->json('data.event.virtual_url'));

        // Unpaid order ticket page hides the joining link; settled order ticket page unlocks it.
        $order = Order::allTenants()->create([
            'organizer_id' => $event->organizer_id,
            'event_id' => $event->id,
            'user_id' => $attendee->id,
            'ticket_code' => 'SFF-VIRT0001',
            'order_number' => 'ORD-2026-880001',
            'customer_name' => $attendee->name,
            'customer_phone' => '+13055550111',
            'email' => $attendee->email,
            'method' => 'zelle',
            'subtotal' => '25.00',
            'total_amount' => '25.00',
            'amount_paid' => '0.00',
            'subtotal_minor' => 2500,
            'total_minor' => 2500,
            'amount_paid_minor' => 0,
            'currency' => 'USD',
            'status' => 'awaiting_payment',
            'secure_ticket_token' => Order::generateSecureTicketToken(),
        ]);

        $this->actingAs($attendee)->get(route('tickets.show', $order))
            ->assertOk()
            ->assertDontSee($secretUrl);

        $order->forceFill(['status' => 'paid', 'amount_paid_minor' => 2500, 'verified_at' => now()])->save();

        // Settled: the page links to the protected join route, never the stream URL itself.
        $this->actingAs($attendee)->get(route('tickets.show', $order))
            ->assertOk()
            ->assertDontSee($secretUrl)
            ->assertSee(route('tickets.join', $order))
            ->assertSee('Use passcode 4422 at the waiting room.');

        $this->actingAs($attendee)->get(route('tickets.join', $order))
            ->assertRedirect($secretUrl)
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'online_event_joined', 'target_id' => (string) $order->id]);

        // Someone else cannot use the join route for this order.
        $stranger = User::create(['name' => 'Stranger', 'email' => 'stranger-join@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        $this->actingAs($stranger)->get(route('tickets.join', $order))->assertNotFound();

        // Refunding the ticket cuts off online access, even with the join link saved.
        $order->forceFill(['status' => 'refunded'])->save();
        $this->actingAs($attendee)->get(route('tickets.join', $order))
            ->assertRedirect(route('tickets.show', $order))
            ->assertSessionHas('error');
    }

    public function test_wallet_blocks_unverified_phone_and_email_fallback_matches(): void
    {
        $event = Event::allTenants()->findOrFail('evt-kingston-harbour-fry');
        $victimOrder = Order::allTenants()->create([
            'organizer_id' => $event->organizer_id,
            'event_id' => $event->id,
            'user_id' => null,
            'is_guest_order' => true,
            'ticket_code' => 'SFF-VICTIM99',
            'order_number' => 'ORD-2026-991122',
            'customer_name' => 'Victim Buyer',
            'customer_phone' => '+13055559988',
            'email' => 'victim@example.test',
            'method' => 'card',
            'payment_reference' => 'pi_secret_victim_ref',
            'subtotal' => '30.00',
            'total_amount' => '30.00',
            'amount_paid' => '30.00',
            'subtotal_minor' => 3000,
            'total_minor' => 3000,
            'amount_paid_minor' => 3000,
            'currency' => 'USD',
            'status' => 'paid',
            'secure_ticket_token' => Order::generateSecureTicketToken(),
        ]);

        $attacker = User::create([
            'name' => 'Attacker User',
            'email' => 'attacker@example.test',
            'phone' => '+13055559988', // unverified phone matching victim's order!
            'phone_verified_at' => null,
            'email_verified_at' => now(),
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
        UserRole::create(['user_id' => $attacker->id, 'role' => AccountType::ATTENDEE->value, 'is_active' => true, 'assigned_at' => now()]);

        $this->actingAs($attacker)->get('/wallet')
            ->assertOk()
            ->assertDontSee($victimOrder->order_number)
            ->assertDontSee('pi_secret_victim_ref');
    }

    public function test_admin_cultural_catalog_enforces_2fa_and_search_analytics_route_is_not_shadowed(): void
    {
        SystemPlatformSetting::current()->update([
            'platform_name' => 'EventBite',
            'mandatory_2fa_for_admins' => true,
        ]);

        $admin = User::create([
            'name' => 'Root System Admin',
            'email' => 'rootadmin-2fa@example.test',
            'email_verified_at' => now(),
            'password' => bcrypt('password123'),
            'status' => 'active',
            'is_system_admin' => true,
            'current_context_role' => AccountType::SYSTEM_ADMIN->value,
        ]);
        UserRole::create([
            'user_id' => $admin->id,
            'role' => AccountType::SYSTEM_ADMIN->value,
            'is_active' => true,
            'assigned_at' => now(),
        ]);

        // Without 2FA enrolled, cultural-catalog write routes are blocked by two-factor.enrolled.
        $this->actingAs($admin)->postJson('/api/v1/admin/cultural-catalog/categories', [
            'name' => 'Blocked Without 2FA',
        ])->assertStatus(403)->assertJson(['two_factor_enrollment_required' => true]);

        // Enroll 2FA and verify /admin/console/events/search-analytics resolves to 200 (not shadowed by /events/{event}).
        $secret = app(TwoFactorService::class)->generateSecret();
        $admin->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();

        $this->actingAs($admin)->get('/admin/console/events/search-analytics')->assertOk();
    }

    public function test_email_webhook_ignores_blank_identifiers_and_password_reset_purges_sessions(): void
    {
        $log = NotificationLog::create([
            'idempotency_key' => 'idem-existing-row-1',
            'provider_message_id' => null,
            'customer_name' => 'Buyer Guest',
            'recipient' => 'buyer@example.test',
            'channel' => 'email',
            'trigger' => 'order_placed',
            'title' => 'Order placed',
            'message' => 'Your order was placed.',
            'status' => 'sent',
        ]);

        $controller = new NotificationWebhookController;
        $emptyWebhookRequest = Request::create('/api/webhooks/email', 'POST', ['RecordType' => 'Bounce']);
        $response = $controller->handleEmailWebhook($emptyWebhookRequest);
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('sent', $log->fresh()->status);

        $user = User::where('email', 'attendee@islandevents.example')->firstOrFail();
        $oldRemember = 'old_remember_token_12345';
        $user->forceFill(['remember_token' => $oldRemember])->save();
        DB::table('sessions')->insert([
            'id' => 'sess_stolen_123',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Test',
            'payload' => 'test',
            'last_activity' => time(),
        ]);

        $plainToken = AuthenticationService::createPasswordResetToken($user->email);
        $reset = AuthenticationService::resetPassword($user->email, $plainToken, 'NewStrongPass99!');
        $this->assertTrue($reset['success']);
        $this->assertNotSame($oldRemember, $user->fresh()->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'sess_stolen_123']);
    }

    public function test_expiring_unpaid_food_reservation_leaves_recipe_ingredients_untouched(): void
    {
        $event = Event::allTenants()->findOrFail('evt-kingston-harbour-fry');
        $attendee = User::where('email', 'attendee@islandevents.example')->firstOrFail();

        $ingredient = Ingredient::create([
            'organizer_id' => $event->organizer_id,
            'event_id' => $event->id,
            'name' => 'Scotch Bonnet Pepper',
            'unit' => 'oz',
            'unit_cost_minor' => 50,
            'currency' => 'USD',
            'stock_quantity' => 20,
            'low_stock_threshold' => 5,
            'is_active' => true,
        ]);
        $dish = MenuItem::allTenants()->create([
            'organizer_id' => $event->organizer_id,
            'event_id' => $event->id,
            'name' => 'Pepper Shrimp Cup',
            'category' => 'Mains',
            'pricing_type' => 'fixed',
            'price_usd' => '12.00',
            'price_jmd' => 0,
            'price_minor' => 1200,
            'currency' => 'USD',
            'available_stock' => 10,
            'is_active' => true,
        ]);
        MenuItemIngredient::create([
            'menu_item_id' => $dish->id,
            'ingredient_id' => $ingredient->id,
            'quantity_per_unit' => 2.5,
        ]);

        HostPaymentPolicy::updateOrCreate(
            ['organizer_id' => $event->organizer_id],
            ['enable_zelle' => true, 'zelle_handle' => 'pay@island.test', 'require_transfer_reference' => false, 'require_sender_name' => false]
        );

        $placed = app(OrderPlacementService::class)->placeOrder($event, [
            'customer_name' => $attendee->name,
            'customer_phone' => '+13055550177',
            'method' => 'zelle',
            'items' => [['menu_item_id' => $dish->id, 'quantity' => 2]],
        ], $attendee);

        $this->assertTrue($placed['success']);
        // Ingredients are consumed at handover, not when an order reserves portions.
        $this->assertEquals(20.0, (float) $ingredient->fresh()->stock_quantity);
        $this->assertSame(8, (int) $dish->fresh()->available_stock);

        $placed['order']->forceFill(['reservation_expires_at' => now()->subMinute()])->save();

        $summary = app(InventoryReservationExpiryService::class)->expire();
        $this->assertSame(1, $summary['expired']);
        $this->assertSame(10, (int) $dish->fresh()->available_stock);
        $this->assertEquals(20.0, (float) $ingredient->fresh()->stock_quantity);
    }

    public function test_policies_and_follower_notifications_work_with_current_schema(): void
    {
        $host = User::where('email', 'host@islandevents.example')->firstOrFail();
        $event = Event::allTenants()->findOrFail('evt-kingston-harbour-fry');

        $otherHost = User::create([
            'name' => 'Other Host',
            'email' => 'otherhost@example.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
        UserRole::create(['user_id' => $otherHost->id, 'role' => AccountType::EVENT_HOST->value, 'is_active' => true, 'assigned_at' => now()]);
        $otherOrg = Organizer::create(['name' => 'Other Org', 'slug' => 'other-org', 'status' => 'active']);
        OrganizerUser::create(['organizer_id' => $otherOrg->id, 'user_id' => $otherHost->id, 'role' => 'event_owner', 'is_active' => true]);

        $this->assertTrue(Gate::forUser($host)->allows('update', $event));
        $this->assertFalse(Gate::forUser($otherHost)->allows('update', $event));

        $order = Order::allTenants()->create([
            'organizer_id' => $event->organizer_id,
            'event_id' => $event->id,
            'ticket_code' => 'SFF-POL00001',
            'order_number' => 'ORD-2026-770001',
            'customer_name' => 'Buyer',
            'customer_phone' => '+13055550111',
            'method' => 'cash',
            'subtotal' => '10.00',
            'total_amount' => '10.00',
            'amount_paid' => '10.00',
            'currency' => 'USD',
            'status' => 'paid',
            'secure_ticket_token' => Order::generateSecureTicketToken(),
        ]);

        $this->assertTrue(Gate::forUser($host)->allows('issueRefund', $order));
        $this->assertFalse(Gate::forUser($otherHost)->allows('issueRefund', $order));

        // Brand-new follower with no saved account_settings row receives notifications by default; opting out suppresses them.
        $follower = User::create([
            'name' => 'New Follower',
            'email' => 'follower@example.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
        OrganizerFollow::create(['user_id' => $follower->id, 'organizer_id' => $event->organizer_id]);
        $notification = new OrganizerEventPublishedNotification($event);
        $this->assertSame(['mail'], $notification->via($follower));

        AccountSettingsService::saveNotificationPreferences($follower, ['marketing' => '0']);
        $this->assertSame([], $notification->via($follower->fresh()));
    }

    public function test_zero_dollar_free_rsvp_succeeds_without_payment_methods_for_member_and_guest(): void
    {
        $organizer = Organizer::create(['name' => 'Community Hub', 'slug' => 'community-hub', 'status' => 'active']);
        HostPaymentPolicy::create([
            'organizer_id' => $organizer->id,
            'enable_cash' => false,
            'enable_card' => false,
            'enable_zelle' => false,
            'enable_cashapp' => false,
            'enable_bank' => false,
        ]);

        $event = Event::allTenants()->create([
            'organizer_id' => $organizer->id,
            'slug' => 'free-community-gathering',
            'title' => 'Free Community Gathering',
            'date_str' => 'Saturday, December 19, 2026',
            'event_date_iso' => now()->addWeeks(2)->toDateString(),
            'time_str' => '2:00 PM - 6:00 PM',
            'venue_name' => 'Community Park',
            'venue_address' => 'Miami, FL',
            'organizer_name' => 'Community Hub',
            'organizer_phone' => '+13055550100',
            'advance_order_deadline' => now()->addWeek(),
            'supports_food_ordering' => false,
            'is_ordering_open' => true,
            'status' => 'published',
            'visibility' => 'public',
            'currency' => 'USD',
            'ticket_tiers' => [[
                'id' => 'free-rsvp',
                'name' => 'Free Community RSVP',
                'priceUSD' => 0,
                'availableStock' => 50,
                'maxPerCustomer' => 4,
                'isActive' => true,
                'visibility' => 'public',
            ]],
        ]);

        // 1. Signed-in buyer completes $0 registration with zero payment methods configured.
        $attendee = User::where('email', 'attendee@islandevents.example')->firstOrFail();
        $this->actingAs($attendee)->post(route('checkout.tickets.save', $event), [
            'tiers' => ['free-rsvp' => 2],
        ])->assertRedirect(route('checkout.review', $event));

        $this->actingAs($attendee)->get(route('checkout.review', $event))
            ->assertOk()
            ->assertSee('No payment needed')
            ->assertSee('Complete registration');

        $placeResponse = $this->actingAs($attendee)->post(route('checkout.place', $event), [
            'customer_name' => $attendee->name,
            'customer_phone' => '+13055550199',
            'quoted_total_minor' => 0,
        ]);

        $memberOrder = Order::withoutGlobalScopes()->where('event_id', $event->id)->where('user_id', $attendee->id)->firstOrFail();
        $placeResponse->assertRedirect(route('tickets.show', $memberOrder));
        $this->assertSame('paid', $memberOrder->status);
        $this->assertSame('free', $memberOrder->method);
        $this->assertNull($memberOrder->reservation_expires_at);
        $this->assertSame(2, Ticket::withoutGlobalScopes()->where('order_id', $memberOrder->id)->count());

        // 2. Guest buyer completes $0 registration with zero payment methods configured.
        auth()->logout();
        $this->get(route('guest.checkout.show', $event))
            ->assertOk()
            ->assertSee('Free registration available');

        $this->post(route('guest.checkout.save', $event), [
            'tiers' => ['free-rsvp' => 1],
            'guest_name' => 'Free Guest',
            'guest_email' => 'freeguest@example.test',
            'guest_phone' => '+13055550188',
        ])->assertRedirect(route('guest.checkout.review', $event));

        $this->post(route('guest.checkout.place', $event), [
            'quoted_total_minor' => 0,
        ])->assertRedirect();

        $guestOrder = Order::withoutGlobalScopes()->where('event_id', $event->id)->where('is_guest_order', true)->firstOrFail();
        $this->assertSame('paid', $guestOrder->status);
        $this->assertSame('free', $guestOrder->method);
        $this->assertSame(1, Ticket::withoutGlobalScopes()->where('order_id', $guestOrder->id)->count());
    }

    public function test_organizer_storefront_renders_bio_socials_reviews_and_links_from_event(): void
    {
        $organizer = Organizer::create([
            'name' => 'Island Sound Collective',
            'slug' => 'island-sound-collective',
            'status' => 'active',
            'business_location' => 'Brooklyn, NY',
            'bio' => 'Curating Caribbean culinary nights and acoustic showcases since 2019.',
            'social_links' => [
                'website' => 'https://islandsound.example.test',
                'instagram' => 'https://instagram.com/islandsound',
                'unsafe' => 'javascript:alert(1)',
            ],
        ]);

        $upcoming = Event::allTenants()->create([
            'organizer_id' => $organizer->id,
            'slug' => 'brooklyn-acoustic-fry',
            'title' => 'Brooklyn Acoustic Fry',
            'date_str' => 'Saturday, December 26, 2026',
            'event_date_iso' => now()->addWeeks(3)->toDateString(),
            'time_str' => '7:00 PM',
            'venue_name' => 'Prospect Hall',
            'venue_address' => 'Brooklyn, NY',
            'organizer_name' => $organizer->name,
            'organizer_phone' => '+17185550199',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
            'visibility' => 'public',
        ]);

        $reviewer = User::where('email', 'attendee@islandevents.example')->firstOrFail();
        EventReview::create([
            'event_id' => $upcoming->id,
            'user_id' => $reviewer->id,
            'rating' => 5,
            'title' => 'Unforgettable music',
            'body' => 'Warm crowd and top-tier hospitality.',
            'is_visible' => true,
        ]);

        $this->get(route('organizers.show', $organizer->slug))
            ->assertOk()
            ->assertSee('Island Sound Collective')
            ->assertSee('Curating Caribbean culinary nights')
            ->assertSee('https://islandsound.example.test', false)
            ->assertDontSee('javascript:alert(1)', false)
            ->assertSee('Unforgettable music')
            ->assertSee('Brooklyn Acoustic Fry');

        $this->get(route('events.show', $upcoming->id))
            ->assertOk()
            ->assertSee(route('organizers.show', $organizer->slug), false);
    }

    public function test_partial_group_check_in_and_single_ticket_split_transfer_isolation(): void
    {
        $event = Event::allTenants()->findOrFail('evt-kingston-harbour-fry');
        $event->forceFill(['allow_ticket_transfers' => true])->save();

        $buyer = User::create([
            'name' => 'Group Buyer',
            'email' => 'groupbuyer@example.test',
            'email_verified_at' => now(),
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
        UserRole::create(['user_id' => $buyer->id, 'role' => AccountType::ATTENDEE->value, 'is_active' => true, 'assigned_at' => now()]);

        $friend = User::create([
            'name' => 'Friend Recipient',
            'email' => 'friendrecipient@example.test',
            'email_verified_at' => now(),
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
        UserRole::create(['user_id' => $friend->id, 'role' => AccountType::ATTENDEE->value, 'is_active' => true, 'assigned_at' => now()]);

        $checker = User::create([
            'name' => 'Gate Checker',
            'email' => 'gatechecker@example.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
        EventWorkerAssignment::create([
            'organizer_id' => $event->organizer_id,
            'event_id' => $event->id,
            'user_id' => $checker->id,
            'worker_role' => 'ticket_checker',
            'status' => 'active',
            'is_active' => true,
        ]);

        $rawMasterToken = Order::generateSecureTicketToken();
        $order = Order::allTenants()->create([
            'organizer_id' => $event->organizer_id,
            'event_id' => $event->id,
            'user_id' => $buyer->id,
            'ticket_code' => 'SFF-GRP40001',
            'order_number' => 'ORD-2026-400001',
            'customer_name' => $buyer->name,
            'customer_phone' => '+13055550144',
            'email' => $buyer->email,
            'method' => 'card',
            'subtotal' => '80.00',
            'total_amount' => '80.00',
            'amount_paid' => '80.00',
            'subtotal_minor' => 8000,
            'total_minor' => 8000,
            'amount_paid_minor' => 8000,
            'currency' => 'USD',
            'status' => 'paid',
            'secure_ticket_token' => $rawMasterToken,
        ]);
        $item = new OrderItem([
            'order_id' => $order->id,
            'ticket_tier_id' => 'ga',
            'name' => 'General Admission',
            'category' => 'Tickets',
            'pricing_type' => 'fixed',
            'base_price' => '20.00',
            'final_item_price' => '20.00',
            'unit_price_minor' => 2000,
            'line_total_minor' => 8000,
            'currency' => 'USD',
            'quantity' => 4,
            'line_type' => OrderItem::TICKET,
        ]);
        $item->id = (string) Str::uuid();
        $item->save();
        app(TicketIssuanceService::class)->issueForOrder($order);
        $tickets = Ticket::withoutGlobalScopes()->where('order_id', $order->id)->orderBy('serial')->get();

        // 1. Transfer Ticket #1 to Friend; Buyer keeps Tickets #2, #3, #4.
        $offer = app(TicketTransferService::class)->start($buyer, $order, $friend->email, 'See you inside!', $tickets[0]->id);
        app(TicketTransferService::class)->accept($friend, basename($offer['link']));

        // Both Buyer and Friend see the booking in their TicketCollectionService, and Friend can open /tickets/{order}
        // seeing ONLY Ticket #1, while Buyer sees "Transferred to friendrecipient@example.test" for Ticket #1.
        $buyerCollection = app(TicketCollectionService::class)->forUser($buyer);
        $friendCollection = app(TicketCollectionService::class)->forUser($friend);
        $this->assertSame(1, $buyerCollection['counts']['upcoming']);
        $this->assertSame(1, $friendCollection['counts']['upcoming']);

        $this->actingAs($buyer)->get(route('tickets.show', $order))
            ->assertOk()
            ->assertSee('Transferred to friendrecipient@example.test')
            ->assertSee('Ticket #2');

        $this->actingAs($friend)->get(route('tickets.show', $order))
            ->assertOk()
            ->assertSee('Ticket #1')
            ->assertDontSee('Ticket #2')
            ->assertDontSee('Replace QR code');

        // 2. Partial group check-in at gate: Buyer arrives first with 1 guest (2 of their 3 remaining seats).
        $firstScan = $this->actingAs($checker)->postJson("/worker/events/{$event->id}/scan", [
            'ticket_code' => $rawMasterToken,
            'admit_quantity' => 2,
        ])->assertOk()->assertJson(['success' => true, 'valid' => true]);

        $this->assertSame(2, $firstScan->json('ticket.admitted_now'));
        $this->assertSame(1, $firstScan->json('ticket.tickets_remaining'));
        $this->assertNull($order->fresh()->checked_in_at);

        // 3. Final member of Buyer's group arrives later and scans the master QR for the last remaining seat.
        $secondScan = $this->actingAs($checker)->postJson("/worker/events/{$event->id}/scan", [
            'ticket_code' => $rawMasterToken,
            'admit_quantity' => 2,
        ])->assertOk()->assertJson(['success' => true, 'valid' => true]);

        $this->assertSame(1, $secondScan->json('ticket.admitted_now'));
        $this->assertSame(0, $secondScan->json('ticket.tickets_remaining'));
        $this->assertNotNull($order->fresh()->checked_in_at);

        // Friend's transferred Ticket #1 is still unadmitted and scans independently!
        $this->assertNull($tickets[0]->fresh()->checked_in_at);
    }
}
