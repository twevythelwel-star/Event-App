<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Audience Intelligence: aggregate customer analytics scoped to the host's
 * organizers — segments, repeat rates, top sellers and promotion performance.
 */
class AudienceIntelligenceTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT = 'evt-kingston-harbour-fry';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function orderFor(User $user, string $eventId = self::EVENT, string $status = 'paid', int $totalMinor = 5000): string
    {
        $event = Event::allTenants()->findOrFail($eventId);
        $id = (string) Str::uuid();
        DB::table('orders')->insert([
            'id' => $id, 'organizer_id' => $event->organizer_id, 'event_id' => $event->id, 'user_id' => $user->id,
            'ticket_code' => 'TCK-'.substr($id, 0, 8), 'order_number' => 'ORD-'.substr($id, 0, 8),
            'customer_name' => $user->name, 'customer_phone' => '555', 'email' => $user->email,
            'method' => 'cash', 'subtotal' => '50.00', 'total_amount' => '50.00', 'amount_paid' => '50.00',
            'currency' => 'USD', 'status' => $status, 'fulfillment_status' => 'unprepared',
            'total_minor' => $totalMinor, 'subtotal_minor' => $totalMinor,
            'amount_paid_minor' => $status === 'paid' ? $totalMinor : 0, 'refunded_minor' => 0,
            'secure_ticket_token' => 'tok_'.$id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_audience_page_loads_for_host_and_is_refused_to_others(): void
    {
        $this->actingAs($this->user('host@islandevents.example'))
            ->get('/host/audience')->assertOk()->assertSee('Audience intelligence');

        $this->actingAs($this->user('attendee@islandevents.example'))
            ->get('/host/audience')->assertRedirect(route('host.apply'))->assertSessionHas('error');
        $this->actingAs($this->user('attendee@islandevents.example'))
            ->getJson('/host/audience')->assertForbidden()->assertJsonPath('error', 'Forbidden');
    }

    public function test_segments_repeat_customers_and_top_sellers_come_from_real_orders(): void
    {
        $attendee = $this->user('attendee@islandevents.example');
        $other = $this->user('admin@islandevents.example'); // any second account

        // attendee: 2 orders on 2 different events → Regular; other: 1 order → New.
        $this->orderFor($attendee);
        $this->orderFor($attendee);
        $this->orderFor($other);

        // A settled ticket line so tier stats populate.
        $orderId = $this->orderFor($attendee);
        DB::table('order_items')->insert([
            'id' => (string) Str::uuid(), 'order_id' => $orderId, 'name' => 'Early Bird',
            'category' => 'Tickets', 'quantity' => 2, 'unit_price_minor' => 2500,
            'line_total_minor' => 5000, 'ticket_tier_id' => 'tier-1', 'line_type' => 'item',
            'base_price' => '25.00', 'final_item_price' => '50.00', 'currency' => 'USD',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->actingAs($this->user('host@islandevents.example'))->get('/host/audience')->assertOk();
        $response->assertSee('Regular')->assertSee('New')->assertSee('Early Bird');
        $this->assertStringContainsString('Customers', $response->getContent());
    }

    public function test_customer_profile_shows_history_and_404s_for_strangers(): void
    {
        $attendee = $this->user('attendee@islandevents.example');
        $this->orderFor($attendee);

        $this->actingAs($this->user('host@islandevents.example'))
            ->get('/host/audience/customers/'.$attendee->id)
            ->assertOk()
            ->assertSee($attendee->name)
            ->assertSee('Purchase history');

        // A user with no orders at this organizer's events gets 404.
        $stranger = User::factory()->create();
        $this->actingAs($this->user('host@islandevents.example'))
            ->get('/host/audience/customers/'.$stranger->id)->assertNotFound();
    }

    public function test_guest_orders_do_not_create_customer_rows(): void
    {
        // Guest orders have user_id null — they must not appear as customers.
        $event = Event::allTenants()->findOrFail(self::EVENT);
        DB::table('orders')->insert([
            'id' => (string) Str::uuid(), 'organizer_id' => $event->organizer_id, 'event_id' => $event->id,
            'user_id' => null, 'is_guest_order' => true,
            'ticket_code' => 'TCK-GUEST1', 'order_number' => 'ORD-GUEST1',
            'customer_name' => 'Guest Buyer', 'guest_name' => 'Guest Buyer', 'guest_email' => 'g@x.com',
            'customer_phone' => '555', 'email' => 'g@x.com',
            'method' => 'cash', 'subtotal' => '25.00', 'total_amount' => '25.00', 'amount_paid' => '25.00',
            'currency' => 'USD', 'status' => 'paid', 'fulfillment_status' => 'unprepared',
            'total_minor' => 2500, 'subtotal_minor' => 2500, 'amount_paid_minor' => 2500, 'refunded_minor' => 0,
            'secure_ticket_token' => 'tok_guest1', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->actingAs($this->user('host@islandevents.example'))->get('/host/audience')->assertOk();
        $response->assertDontSee('Guest Buyer');
    }
}
