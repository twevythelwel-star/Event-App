<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\TenantRole;
use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Events\NameBadgeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Printable name badges and the self check-in kiosk: badges carry a signed "genuine badge" QR (never the ticket
 * token), and the kiosk prints a guest's badge only after their ticket checked in through the gate endpoint.
 */
class NameBadgesAndKioskTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $organizer = Organizer::create(['name' => 'Badge Org', 'slug' => 'badge-org', 'status' => 'active']);
        $this->event = Event::allTenants()->create([
            'organizer_id' => $organizer->id, 'slug' => 'summit', 'title' => 'Island Tech Summit',
            'date_str' => 'Saturday, December 19, 2026', 'time_str' => '9:00 AM - 5:00 PM',
            'starts_at' => now()->subHour(), 'ends_at' => now()->addHours(7),
            'venue_name' => 'Hall', 'venue_address' => 'Kingston', 'organizer_name' => 'Badge Org',
            'organizer_phone' => '+18765550000', 'advance_order_deadline' => now()->subDay(), 'currency' => 'USD',
            'status' => 'published', 'is_ordering_open' => true,
            'ticket_tiers' => [['id' => 'speaker', 'name' => 'Speaker', 'price_usd' => 10, 'quantity_available' => 10, 'max_per_order' => 4]],
        ]);
    }

    private function worker(string $role): User
    {
        $user = User::factory()->create(['status' => 'active']);
        EventWorkerAssignment::create([
            'organizer_id' => $this->event->organizer_id, 'event_id' => $this->event->id, 'user_id' => $user->id,
            'worker_role' => $role, 'station_assignment' => 'all', 'status' => 'active', 'is_active' => true,
        ]);

        return $user;
    }

    private function soldOrder(): Order
    {
        $this->actingAs($this->worker('payment_clerk'))->post(route('worker.walk-up', $this->event->id), [
            'customer_name' => 'Ada Lovelace', 'customer_phone' => '+18765550199',
            'items' => [['id' => 'speaker', 'quantity' => 1]], 'amount_tendered' => '10.00',
        ])->assertSessionHas('pos_sale');

        return Order::withoutGlobalScopes()->where('event_id', $this->event->id)->sole();
    }

    public function test_kiosk_checks_a_guest_in_through_the_gate_and_only_then_prints_their_badge(): void
    {
        $order = $this->soldOrder();
        $staff = $this->worker('ticket_checker');
        $ticket = Ticket::withoutGlobalScopes()->where('order_id', $order->id)->sole();

        $this->actingAs($staff)->get(route('worker.kiosk', $this->event->id))->assertOk()->assertSee('Scan your ticket');
        $this->actingAs($staff)->get(route('worker.kiosk.badge', [$this->event->id, $order->order_number]))->assertNotFound();

        $this->actingAs($staff)->postJson(route('worker.scan', $this->event->id), ['ticket_code' => (string) $ticket->token_encrypted])
            ->assertOk()->assertJsonPath('valid', true);

        $badge = $this->actingAs($staff)->get(route('worker.kiosk.badge', [$this->event->id, $order->order_number]))
            ->assertOk()->assertSee('Ada Lovelace')->assertSee('Speaker');
        $this->assertStringNotContainsString((string) $ticket->token_encrypted, (string) $badge->getContent());

        $outsider = User::factory()->create(['status' => 'active']);
        $this->actingAs($outsider)->get(route('worker.kiosk', $this->event->id))->assertForbidden();
    }

    public function test_host_prints_badges_whose_qr_opens_a_signed_card_that_does_not_admit(): void
    {
        $host = User::factory()->create(['status' => 'active']);
        UserRole::create(['user_id' => $host->id, 'role' => AccountType::EVENT_HOST->value]);
        OrganizerUser::create(['organizer_id' => $this->event->organizer_id, 'user_id' => $host->id,
            'role' => TenantRole::EVENT_OWNER->value, 'is_active' => true]);
        $order = $this->soldOrder();
        $ticket = Ticket::withoutGlobalScopes()->where('order_id', $order->id)->sole();

        $this->actingAs($host)->get(route('host.events.badges', $this->event->id))
            ->assertOk()->assertSee('Ada Lovelace')->assertSee('1 badge(s)');

        auth()->logout();
        $this->get(route('badges.verify', $ticket->id))->assertForbidden();
        $this->get(app(NameBadgeService::class)->verifyUrl($ticket))
            ->assertOk()->assertSee('Ada Lovelace')->assertSee('does not admit anyone');
    }
}
