<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventLostFoundItem;
use App\Models\User;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Phase 1 safety ops: venue capacity occupancy + dedicated lost-and-found. */
class SafetyOpsPhase1Test extends TestCase
{
    use RefreshDatabase;

    private const EVENT = 'evt-kingston-harbour-fry';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
    }

    private function host(): User
    {
        return User::where('email', 'host@islandevents.example')->firstOrFail();
    }

    private function event(): Event
    {
        return Event::allTenants()->findOrFail(self::EVENT);
    }

    public function test_lost_found_item_lifecycle(): void
    {
        $event = $this->event();

        $this->actingAs($this->host())->post(route('host.events.emergency.lost-found.store', $event->id), [
            'description' => 'Black jacket',
            'found_location' => 'North gate',
            'found_by_name' => 'Maria',
        ])->assertRedirect();

        $item = EventLostFoundItem::firstOrFail();
        $this->assertSame('stored', $item->status);
        $this->assertSame($event->id, $item->event_id);
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'lost_found_item_logged']);

        $this->actingAs($this->host())->post(route('host.events.emergency.lost-found.update', [$event->id, $item->id]), [
            'status' => 'claimed', 'claimant_name' => 'Devon', 'claimant_contact' => 'devon@example.test',
        ])->assertRedirect();

        $item->refresh();
        $this->assertSame('claimed', $item->status);
        $this->assertNotNull($item->resolved_at);
        $this->assertSame('Devon', $item->claimant_name);

        $this->actingAs($this->host())->get(route('host.events.emergency', $event->id))
            ->assertOk()->assertSeeText('Black jacket')->assertSeeText('Lost & found');
    }

    public function test_lost_found_is_event_scoped(): void
    {
        $event = $this->event();
        $other = $event->replicate();
        $other->id = (string) Str::uuid();
        $other->slug = 'other-'.uniqid();
        $other->title = 'Other Event';
        $other->save();
        $foreign = EventLostFoundItem::create(['event_id' => $other->id, 'description' => 'Foreign item', 'status' => 'stored']);

        $this->actingAs($this->host())->post(route('host.events.emergency.lost-found.update', [$event->id, $foreign->id]), [
            'status' => 'claimed',
        ])->assertNotFound();
    }

    public function test_venue_capacity_shows_occupancy_on_command_center(): void
    {
        $event = $this->event();
        DB::table('venue_layouts')->updateOrInsert(['event_id' => $event->id], [
            'capacity' => 2, 'width' => 1000, 'height' => 640,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // Two checked-in orders → 100% occupancy warning.
        foreach (range(1, 2) as $i) {
            $id = (string) Str::uuid();
            DB::table('orders')->insert([
                'id' => $id, 'organizer_id' => $event->organizer_id, 'event_id' => $event->id,
                'user_id' => $this->host()->id,
                'ticket_code' => 'TCK-CAP'.$i, 'order_number' => 'ORD-CAP'.$i,
                'customer_name' => 'Cap Test', 'customer_phone' => '1', 'email' => 'cap@test.dev',
                'method' => 'card', 'payment_reference' => 'pi_cap'.$i,
                'subtotal' => '10.00', 'total_amount' => '10.00', 'amount_paid' => '10.00',
                'currency' => 'USD', 'status' => 'paid', 'fulfillment_status' => 'unprepared',
                'total_minor' => 1000, 'subtotal_minor' => 1000, 'amount_paid_minor' => 1000, 'refunded_minor' => 0,
                'checked_in_at' => now(),
                'secure_ticket_token' => 'tok_cap_'.$i, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->actingAs($this->host())->get(route('host.events.emergency', $event->id))
            ->assertOk()
            ->assertSeeText('venue capacity')
            ->assertSeeText('over capacity');
    }
}
