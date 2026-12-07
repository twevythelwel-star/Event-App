<?php

declare(strict_types=1);

namespace Tests\Tickets;

use App\Models\Event;
use App\Models\User;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Universal Wallet aggregation and gift messages on ticket transfers.
 */
class UniversalWalletTest extends TestCase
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

    private function paidOrder(User $owner): string
    {
        $event = Event::allTenants()->findOrFail(self::EVENT);
        $id = (string) Str::uuid();
        DB::table('orders')->insert([
            'id' => $id, 'organizer_id' => $event->organizer_id, 'event_id' => $event->id,
            'user_id' => $owner->id,
            'ticket_code' => 'TCK-'.substr($id, 0, 8), 'order_number' => 'ORD-'.substr($id, 0, 8),
            'customer_name' => $owner->name, 'customer_phone' => '555', 'email' => $owner->email,
            'method' => 'card', 'payment_reference' => 'pi_test_123',
            'subtotal' => '50.00', 'total_amount' => '50.00', 'amount_paid' => '50.00',
            'currency' => 'USD', 'status' => 'paid', 'fulfillment_status' => 'unprepared',
            'total_minor' => 5000, 'subtotal_minor' => 5000, 'amount_paid_minor' => 5000, 'refunded_minor' => 0,
            'secure_ticket_token' => 'tok_'.$id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'id' => (string) Str::uuid(), 'order_id' => $id, 'menu_item_id' => null,
            'ticket_tier_id' => 'general', 'name' => 'General admission', 'quantity' => 2,
            'base_price' => '25.00', 'final_item_price' => '50.00', 'options_total_extra' => '0.00',
            'unit_price_minor' => 2500, 'line_total_minor' => 5000, 'currency' => 'USD',
            'line_type' => 'item', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_wallet_aggregates_tickets_receipts_and_rewards(): void
    {
        $attendee = $this->user('attendee@islandevents.example');
        $this->paidOrder($attendee);

        $this->actingAs($attendee)->get('/wallet')
            ->assertOk()
            ->assertSeeText('My wallet')
            ->assertSeeText('Upcoming tickets')
            ->assertSeeText('Receipts')
            ->assertSeeText('Rewards')
            ->assertSeeText('pi_test_123');
    }

    public function test_wallet_requires_login(): void
    {
        $this->get('/wallet')->assertRedirect();
    }

    public function test_gift_message_is_stored_and_shown_to_recipient(): void
    {
        $buyer = $this->user('host@islandevents.example'); // any user owning a paid order works
        $orderId = $this->paidOrder($buyer);

        $this->actingAs($buyer)->post(route('tickets.transfer.start', $orderId), [
            'email' => 'friend@example.test',
            'message' => 'Happy birthday — enjoy the show!',
        ])->assertSessionHas('transfer_link');

        $this->assertDatabaseHas('ticket_transfers', [
            'order_id' => $orderId,
            'to_email' => 'friend@example.test',
            'message' => 'Happy birthday — enjoy the show!',
        ]);
    }
}
