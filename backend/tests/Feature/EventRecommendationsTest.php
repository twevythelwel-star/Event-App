<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\OrganizerFollow;
use App\Models\User;
use App\Services\Discovery\EventRecommendations;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Personalized "Recommended for you" picks from follows, past orders and event kinds.
 */
class EventRecommendationsTest extends TestCase
{
    use RefreshDatabase;

    private function organizer(string $name): Organizer
    {
        return Organizer::create(['name' => $name, 'slug' => str($name)->slug()->value(), 'status' => 'active']);
    }

    private function event(Organizer $organizer, string $title, string $category, int $daysAhead = 7): Event
    {
        return Event::allTenants()->create([
            'organizer_id' => $organizer->id,
            'slug' => str($title)->slug()->value(),
            'title' => $title,
            'category' => $category,
            'date_str' => now()->addDays($daysAhead)->format('l, F j, Y'),
            'event_date_iso' => now()->addDays($daysAhead)->toDateString(),
            'time_str' => '6:00 PM - 11:00 PM',
            'venue_name' => 'Hall',
            'venue_address' => 'Miami, FL',
            'organizer_name' => $organizer->name,
            'organizer_phone' => '+13055550100',
            'advance_order_deadline' => now()->addDays($daysAhead - 1),
            'status' => 'published',
            'visibility' => 'public',
        ]);
    }

    public function test_picks_are_ranked_by_follows_past_organizers_and_kinds_and_skip_booked_events(): void
    {
        $user = User::create(['name' => 'Fan', 'email' => 'fan@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        $followed = $this->organizer('Followed Sounds');
        $visited = $this->organizer('Visited Kitchen');
        $stranger = $this->organizer('Stranger Promotions');

        $pastFeast = $this->event($visited, 'Past Feast', 'Food Festival', 3);
        Order::allTenants()->create([
            'organizer_id' => $visited->id, 'event_id' => $pastFeast->id, 'user_id' => $user->id,
            'ticket_code' => 'REC-1', 'order_number' => 'ORD-REC-1', 'customer_name' => 'Fan', 'customer_phone' => '+13055550111',
            'method' => 'cash', 'subtotal' => 10, 'total_amount' => 10, 'currency' => 'USD', 'status' => 'paid',
            'secure_ticket_token' => Order::generateSecureTicketToken(),
        ]);
        OrganizerFollow::create(['user_id' => $user->id, 'organizer_id' => $followed->id]);

        $followedShow = $this->event($followed, 'Followed Show', 'Concert', 20);
        $visitedNext = $this->event($visited, 'Visited Next', 'Workshop', 10);
        $sameKind = $this->event($stranger, 'Stranger Food Fair', 'Food Festival', 5);
        $this->event($stranger, 'Unrelated Gala', 'Gala', 4);

        $picks = app(EventRecommendations::class)->forUser($user);

        $this->assertSame(
            [$followedShow->id, $visitedNext->id, $sameKind->id],
            $picks->map(fn ($pick) => $pick['event']->id)->all(),
            'Followed organizer, then past organizer, then matching kind; booked and unrelated events are left out.'
        );
        $this->assertSame('From Followed Sounds, who you follow', $picks[0]['reason']);
        $this->assertSame('Because you like Food Festival', $picks[2]['reason']);
    }

    public function test_new_accounts_get_no_picks_and_the_dashboard_shows_picks_with_reasons(): void
    {
        $newcomer = User::create(['name' => 'New', 'email' => 'new-rec@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        $this->assertTrue(app(EventRecommendations::class)->forUser($newcomer)->isEmpty());

        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
        $attendee = User::where('email', 'attendee@islandevents.example')->firstOrFail();
        $organizer = $this->organizer('Dashboard Beats');
        $this->event($organizer, 'Dashboard Beats Live', 'Concert', 6);
        OrganizerFollow::create(['user_id' => $attendee->id, 'organizer_id' => $organizer->id]);

        $this->actingAs($attendee)->get(route('attendee.dashboard'))
            ->assertOk()
            ->assertSee('Recommended for you')
            ->assertSee('Dashboard Beats Live')
            ->assertSee('From Dashboard Beats, who you follow');
    }
}
