<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\TenantRole;
use App\Models\Event;
use App\Models\EventInquiry;
use App\Models\HostPaymentPolicy;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Models\UserRole;
use App\Services\TicketIssuanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class PhaseZeroWiringTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private User $host;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizer = Organizer::create([
            'name' => 'Island Soul Collective',
            'slug' => 'island-soul-collective',
            'status' => 'active',
        ]);

        $this->host = User::factory()->create([
            'email' => 'host@islandsoul.test',
            'status' => 'active',
        ]);
        UserRole::create(['user_id' => $this->host->id, 'role' => AccountType::EVENT_HOST->value]);
        OrganizerUser::create([
            'organizer_id' => $this->organizer->id,
            'user_id' => $this->host->id,
            'role' => TenantRole::EVENT_OWNER->value,
            'is_active' => true,
        ]);

        $this->event = Event::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'slug' => 'sunday-cookout',
            'title' => 'Sunday Cookout',
            'date_str' => 'Sunday, December 20, 2026',
            'time_str' => '4:00 PM - 10:00 PM',
            'event_date_iso' => now()->addDays(10)->toDateString(),
            'starts_at' => now()->addDays(10)->setTime(16, 0),
            'ends_at' => now()->addDays(10)->setTime(22, 0),
            'timezone' => 'America/New_York',
            'currency' => 'USD',
            'venue_name' => 'Bayfront Lawn',
            'venue_address' => '301 Biscayne Blvd, Miami, FL',
            'organizer_name' => 'Island Soul Collective',
            'organizer_phone' => '+13055550100',
            'organizer_email' => 'private-host@islandsoul.test',
            'advance_order_deadline' => now()->addDays(9),
            'packaging_fee_jmd' => 0,
            'status' => 'published',
            'visibility' => 'public',
            'is_ordering_open' => true,
            'supports_food_ordering' => true,
            'food_order_modification_deadline_hours' => 24,
            'ticket_tiers' => [
                ['id' => 'ga', 'name' => 'General Admission', 'price_usd' => 25, 'quantity_available' => 100, 'max_per_order' => 6],
            ],
        ]);

        HostPaymentPolicy::create([
            'organizer_id' => $this->organizer->id,
            'enable_cash' => true,
        ]);
    }

    public function test_w1_pdf_passes_and_tax_invoice_links_render_across_ticket_and_wallet_views(): void
    {
        $buyer = User::factory()->create(['status' => 'active']);

        $order = Order::withoutGlobalScopes()->create([
            'id' => (string) Str::uuid(),
            'organizer_id' => $this->organizer->id,
            'event_id' => $this->event->id,
            'user_id' => $buyer->id,
            'order_number' => 'ORD-W1PDF01',
            'ticket_code' => 'EB-W1PDF01',
            'secure_ticket_token' => 'tok_w1_pdf_0001',
            'customer_name' => $buyer->name,
            'email' => $buyer->email,
            'customer_phone' => '+13055550111',
            'method' => 'cash',
            'status' => 'paid',
            'fulfillment_status' => 'unprepared',
            'currency' => 'USD',
            'subtotal_minor' => 2500,
            'total_minor' => 2500,
            'amount_paid_minor' => 2500,
            'total_amount' => '25.00',
        ]);

        OrderItem::create([
            'id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'organizer_id' => $this->organizer->id,
            'line_type' => OrderItem::TICKET,
            'ticket_tier_id' => 'ga',
            'name' => 'General Admission',
            'category' => 'Tickets',
            'pricing_type' => 'fixed',
            'base_price' => '25.00',
            'unit_price_minor' => 2500,
            'line_total_minor' => 2500,
            'quantity' => 1,
            'currency' => 'USD',
        ]);

        $this->assertSame(1, app(TicketIssuanceService::class)->issueForOrder($order));

        $this->actingAs($buyer)
            ->get(route('tickets.show', $order))
            ->assertOk()
            ->assertSee('Download PDF passes')
            ->assertSee('Invoice PDF')
            ->assertSee(route('tickets.print-passes', $order).'?format=pdf', false)
            ->assertSee(route('tickets.invoice', $order).'?format=pdf', false);

        $this->actingAs($buyer)
            ->get(route('wallet.index'))
            ->assertOk()
            ->assertSee(route('tickets.invoice', ['order' => $order->id, 'format' => 'pdf']), false);
    }

    public function test_w2_ticketing_studio_repeater_script_carries_csp_nonce(): void
    {
        $response = $this->actingAs($this->host)
            ->get(route('events.ticketing', $this->event->id))
            ->assertOk();

        $html = $response->getContent();
        $this->assertMatchesRegularExpression('/<script\s+nonce="[^"]+">\s*document\.querySelectorAll\(\'\[data-repeat\]\'\)/s', (string) $html);
    }

    public function test_w3_public_event_page_hides_raw_organizer_mailto_and_host_can_reply_in_inbox(): void
    {
        Mail::fake();

        $this->get(route('events.show', $this->event->id))
            ->assertOk()
            ->assertDontSee('mailto:private-host@islandsoul.test', false)
            ->assertSee('#ask-the-organizer', false);

        $inquiry = EventInquiry::create([
            'event_id' => $this->event->id,
            'organizer_id' => $this->organizer->id,
            'sender_name' => 'Maya Lin',
            'sender_email' => 'maya@example.test',
            'subject' => 'Vegan options?',
            'message' => 'Are the plantains cooked in separate oil?',
            'status' => 'sent',
        ]);

        $this->actingAs($this->host)
            ->get(route('host.events.communication', $this->event->id))
            ->assertOk()
            ->assertSee('Pre-purchase attendee questions')
            ->assertSee('1 awaiting reply')
            ->assertSee('Vegan options?')
            ->assertSee('Are the plantains cooked in separate oil?');

        $this->actingAs($this->host)
            ->post(route('host.events.communication.inquiries.reply', [$this->event->id, $inquiry->id]), [
                'reply_message' => 'Yes! Dedicated fryer for all vegan sides.',
            ])
            ->assertRedirect();

        $this->assertSame('replied', $inquiry->fresh()->status);
    }

    public function test_w4_attendee_can_modify_food_order_from_ticket_page_before_cutoff(): void
    {
        $buyer = User::factory()->create(['status' => 'active']);
        $dish = MenuItem::withoutGlobalScopes()->create([
            'id' => (string) Str::uuid(),
            'organizer_id' => $this->organizer->id,
            'event_id' => $this->event->id,
            'name' => 'Jerk Chicken Plate',
            'category' => 'Mains',
            'pricing_type' => 'fixed',
            'price_usd' => 15.00,
            'base_price_minor' => 1500,
            'currency' => 'USD',
            'quantity_available' => 40,
            'remaining_stock' => 38,
            'is_active' => true,
        ]);

        $order = Order::withoutGlobalScopes()->create([
            'id' => (string) Str::uuid(),
            'organizer_id' => $this->organizer->id,
            'event_id' => $this->event->id,
            'user_id' => $buyer->id,
            'order_number' => 'ORD-W4MOD01',
            'ticket_code' => 'EB-W4MOD01',
            'secure_ticket_token' => 'tok_w4_mod_0001',
            'customer_name' => $buyer->name,
            'email' => $buyer->email,
            'customer_phone' => '+13055550122',
            'method' => 'cash',
            'status' => 'awaiting_payment',
            'fulfillment_status' => 'unprepared',
            'currency' => 'USD',
            'subtotal_minor' => 3000,
            'total_minor' => 3000,
            'amount_paid_minor' => 0,
            'total_amount' => '30.00',
        ]);

        $foodLine = OrderItem::create([
            'id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'organizer_id' => $this->organizer->id,
            'line_type' => OrderItem::ITEM,
            'menu_item_id' => $dish->id,
            'name' => $dish->name,
            'category' => 'Mains',
            'pricing_type' => 'fixed',
            'base_price' => '15.00',
            'unit_price_minor' => 1500,
            'line_total_minor' => 3000,
            'quantity' => 2,
            'currency' => 'USD',
            'preparation_status' => 'pending',
        ]);

        $this->actingAs($buyer)
            ->get(route('tickets.show', $order))
            ->assertOk()
            ->assertSee('Modify food order or pickup window');

        $this->actingAs($buyer)
            ->post(route('tickets.modify', $order), [
                'items' => [
                    [
                        'order_item_id' => $foodLine->id,
                        'menu_item_id' => $dish->id,
                        'quantity' => 3,
                        'special_instructions' => 'Extra plantain please',
                    ],
                ],
                'dietary_notes' => 'halal, nut-free',
            ])
            ->assertRedirect(route('tickets.show', $order));

        $order->refresh();
        $this->assertSame(3, (int) $foodLine->fresh()->quantity);
        $this->assertSame('Extra plantain please', $foodLine->fresh()->special_instructions);
        $this->assertSame(['halal', 'nut_free'], $order->dietary_requirements);
        $this->assertDatabaseHas('order_modifications', ['order_id' => $order->id]);
    }

    public function test_w5_and_w6_host_settings_supports_card_toggle_stripe_connect_and_team_cohosts(): void
    {
        config([
            'payments.stripe.secret_key' => 'sk_test_123',
            'payments.stripe.publishable_key' => 'pk_test_123',
            'payments.stripe.webhook_secret' => 'whsec_test_123',
        ]);

        Http::fake([
            'https://api.stripe.com/v1/accounts' => Http::response([
                'id' => 'acct_test_999',
                'charges_enabled' => false,
                'payouts_enabled' => false,
                'details_submitted' => false,
            ]),
            'https://api.stripe.com/v1/account_links' => Http::response([
                'url' => 'https://connect.stripe.com/setup/e/acct_test_999/abc',
            ]),
        ]);

        $this->actingAs($this->host)
            ->get(route('settings.show'))
            ->assertOk()
            ->assertDontSee('Card payments are not available yet.')
            ->assertSee('Stripe Connect (Cards, Apple Pay & Google Pay)')
            ->assertSee('Team & co-hosts');

        $this->actingAs($this->host)
            ->post(route('settings.host'), [
                'enable_card' => '1',
                'enable_cash' => '1',
            ])
            ->assertRedirect();

        $this->assertTrue((bool) HostPaymentPolicy::where('organizer_id', $this->organizer->id)->value('enable_card'));

        $this->actingAs($this->host)
            ->post(route('settings.host.stripe.connect'))
            ->assertRedirect('https://connect.stripe.com/setup/e/acct_test_999/abc');

        $this->assertSame('acct_test_999', $this->organizer->fresh()->stripe_account_id);

        // W6: Add a Co-Host, verify last-owner protection, and remove co-host.
        $cohost = User::factory()->create(['email' => 'cohost@islandsoul.test', 'status' => 'active']);

        $this->actingAs($this->host)
            ->post(route('settings.host.team.store'), [
                'email' => 'cohost@islandsoul.test',
                'role' => TenantRole::EVENT_SUPERVISOR->value,
                'station_assignment' => 'Main Gate',
            ])
            ->assertRedirect(route('settings.show').'#team');

        $membership = OrganizerUser::where('organizer_id', $this->organizer->id)
            ->where('user_id', $cohost->id)
            ->firstOrFail();
        $this->assertSame(TenantRole::EVENT_SUPERVISOR, $membership->role);
        $this->assertSame('Main Gate', $membership->station_assignment);

        // Last active EVENT_OWNER cannot delete themselves.
        $ownerMembership = OrganizerUser::where('organizer_id', $this->organizer->id)
            ->where('user_id', $this->host->id)
            ->firstOrFail();
        $this->actingAs($this->host)
            ->delete(route('settings.host.team.destroy', $ownerMembership->id))
            ->assertSessionHasErrors('team_email');
        $this->assertDatabaseHas('organizer_users', ['id' => $ownerMembership->id]);

        // Removing the supervisor works cleanly.
        $this->actingAs($this->host)
            ->delete(route('settings.host.team.destroy', $membership->id))
            ->assertRedirect(route('settings.show').'#team');
        $this->assertDatabaseMissing('organizer_users', ['id' => $membership->id]);
    }

    public function test_w6_owner_can_pause_a_team_member_but_not_demote_the_last_owner(): void
    {
        $supervisor = User::factory()->create(['status' => 'active']);
        $membership = OrganizerUser::create([
            'organizer_id' => $this->organizer->id,
            'user_id' => $supervisor->id,
            'role' => TenantRole::EVENT_SUPERVISOR->value,
            'is_active' => true,
        ]);

        $this->actingAs($this->host)
            ->get(route('settings.show'))
            ->assertOk()
            ->assertSee('Pause');

        $this->actingAs($this->host)
            ->patch(route('settings.host.team.update', $membership->id), [
                'role' => TenantRole::EVENT_SUPERVISOR->value,
                'is_active' => '0',
            ])
            ->assertRedirect(route('settings.show').'#team');
        $this->assertFalse((bool) $membership->fresh()->is_active);

        $ownerMembership = OrganizerUser::where('organizer_id', $this->organizer->id)
            ->where('user_id', $this->host->id)
            ->firstOrFail();
        $this->actingAs($this->host)
            ->patch(route('settings.host.team.update', $ownerMembership->id), [
                'role' => TenantRole::TICKET_CHECKER->value,
            ])
            ->assertSessionHasErrors('team_email');
        $this->assertSame(TenantRole::EVENT_OWNER, $ownerMembership->fresh()->role);
    }

    public function test_w3_inquiry_stays_open_when_the_reply_email_fails_and_status_can_be_archived(): void
    {
        $inquiry = EventInquiry::create([
            'event_id' => $this->event->id,
            'organizer_id' => $this->organizer->id,
            'sender_name' => 'Maya Lin',
            'sender_email' => 'maya@example.test',
            'subject' => 'Parking?',
            'message' => 'Is there parking on site?',
            'status' => 'sent',
        ]);

        Mail::shouldReceive('raw')->once()->andThrow(new \RuntimeException('SMTP down'));

        $this->actingAs($this->host)
            ->post(route('host.events.communication.inquiries.reply', [$this->event->id, $inquiry->id]), [
                'reply_message' => 'Yes, the north lot is free.',
            ])
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertSame('sent', $inquiry->fresh()->status);

        $this->actingAs($this->host)
            ->post(route('host.events.communication.inquiries.status', [$this->event->id, $inquiry->id]), [
                'status' => 'archived',
            ])
            ->assertRedirect();
        $this->assertSame('archived', $inquiry->fresh()->status);
    }

    public function test_w5_stripe_return_enables_cards_once_the_connected_account_is_active(): void
    {
        config([
            'payments.stripe.secret_key' => 'sk_test_123',
            'payments.stripe.publishable_key' => 'pk_test_123',
            'payments.stripe.webhook_secret' => 'whsec_test_123',
        ]);
        $this->organizer->forceFill(['stripe_account_id' => 'acct_test_ready'])->save();

        Http::fake([
            'https://api.stripe.com/v1/accounts/acct_test_ready' => Http::response([
                'id' => 'acct_test_ready',
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'details_submitted' => true,
            ]),
        ]);

        $this->actingAs($this->host)
            ->get(route('settings.host.stripe.return'))
            ->assertRedirect(route('settings.show').'#payments');

        $this->assertSame('enabled', $this->organizer->fresh()->stripe_connect_status);
        $this->assertTrue((bool) HostPaymentPolicy::where('organizer_id', $this->organizer->id)->value('enable_card'));
    }
}
