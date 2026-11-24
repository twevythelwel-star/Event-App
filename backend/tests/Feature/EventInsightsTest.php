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
 * Event Insights: plain-language explanations tagged confirmed vs estimate,
 * computed only from real records.
 */
class EventInsightsTest extends TestCase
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

    private function host(): User
    {
        return $this->user('host@islandevents.example');
    }

    private function orderWithTicket(int $qty = 2): string
    {
        $event = Event::allTenants()->findOrFail(self::EVENT);
        $id = (string) Str::uuid();
        DB::table('orders')->insert([
            'id' => $id, 'organizer_id' => $event->organizer_id, 'event_id' => $event->id,
            'user_id' => $this->user('attendee@islandevents.example')->id,
            'ticket_code' => 'TCK-'.substr($id, 0, 8), 'order_number' => 'ORD-'.substr($id, 0, 8),
            'customer_name' => 'Attendee', 'customer_phone' => '555', 'email' => 'attendee@islandevents.example',
            'method' => 'card', 'subtotal' => '50.00', 'total_amount' => '50.00', 'amount_paid' => '50.00',
            'currency' => 'USD', 'status' => 'paid', 'fulfillment_status' => 'unprepared',
            'total_minor' => 5000, 'subtotal_minor' => 5000, 'amount_paid_minor' => 5000, 'refunded_minor' => 0,
            'secure_ticket_token' => 'tok_'.$id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'id' => (string) Str::uuid(), 'order_id' => $id, 'menu_item_id' => null,
            'ticket_tier_id' => 'general', 'name' => 'General Admission', 'quantity' => $qty,
            'base_price' => '25.00', 'final_item_price' => '50.00', 'options_total_extra' => '0.00',
            'unit_price_minor' => 2500, 'line_total_minor' => 5000, 'currency' => 'USD',
            'line_type' => 'item', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_insights_page_loads_for_host_and_hides_from_others(): void
    {
        $this->actingAs($this->host())
            ->get('/host/events/'.self::EVENT.'/insights')
            ->assertOk()
            ->assertSeeText('Sales intelligence')
            ->assertSeeText('Food intelligence')
            ->assertSeeText('Financial intelligence')
            ->assertSeeText('Operational intelligence')
            ->assertSeeText('Confirmed')
            ->assertSeeText('Estimate');

        $this->actingAs($this->user('attendee@islandevents.example'))
            ->get('/host/events/'.self::EVENT.'/insights')
            ->assertNotFound();
    }

    public function test_sales_insights_use_real_order_data(): void
    {
        $this->orderWithTicket(3);

        $response = $this->actingAs($this->host())->get('/host/events/'.self::EVENT.'/insights')->assertOk();
        $response->assertSeeText('General Admission')
            ->assertSeeText('best seller')
            ->assertSeeText('How we calculated this');
    }

    public function test_financial_insight_reflects_settled_revenue(): void
    {
        $this->orderWithTicket(1);

        $this->actingAs($this->host())->get('/host/events/'.self::EVENT.'/insights')
            ->assertSeeText('Current financial position')
            ->assertSeeText('USD 50.00');
    }

    public function test_operational_insight_counts_checkins_and_staff(): void
    {
        $orderId = $this->orderWithTicket(1);
        DB::table('orders')->where('id', $orderId)->update(['checked_in_at' => now()]);

        $this->actingAs($this->host())->get('/host/events/'.self::EVENT.'/insights')
            ->assertSeeText('Check-ins')
            ->assertSeeText('checked in')
            ->assertSeeText('Staffing');
    }
}
