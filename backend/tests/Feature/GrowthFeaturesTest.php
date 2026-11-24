<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventReview;
use App\Models\OrganizerFollow;
use App\Models\User;
use App\Notifications\OrganizerEventPublishedNotification;
use App\Services\AccountSettingsService;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The growth-layer features added on top of the existing commerce core:
 * reviews & ratings, organizer follows, calendar feeds, fundraising goals
 * and the host attendee directory.
 */
class GrowthFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private const OWN_EVENT = 'evt-kingston-harbour-fry';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function paidOrder(User $user, string $eventId = self::OWN_EVENT): string
    {
        $event = Event::allTenants()->findOrFail($eventId);
        $id = (string) Str::uuid();
        DB::table('orders')->insert([
            'id' => $id, 'organizer_id' => $event->organizer_id, 'event_id' => $event->id, 'user_id' => $user->id,
            'ticket_code' => 'TCK-'.substr($id, 0, 8), 'order_number' => 'ORD-'.substr($id, 0, 8),
            'customer_name' => $user->name, 'customer_phone' => '555', 'email' => $user->email,
            'method' => 'cash', 'subtotal' => '10.00', 'total_amount' => '10.00', 'amount_paid' => '10.00',
            'currency' => 'USD', 'status' => 'paid', 'fulfillment_status' => 'unprepared',
            'secure_ticket_token' => 'tok_'.$id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    // ---------- Reviews ----------

    public function test_customer_with_paid_order_can_review_and_event_shows_rating(): void
    {
        $attendee = $this->user('attendee@islandevents.example');
        $this->paidOrder($attendee);

        $this->actingAs($attendee)->post('/events/'.self::OWN_EVENT.'/review', [
            'rating' => 5, 'title' => 'Best fry ever', 'body' => 'Incredible jerk pork and vibes.',
        ])->assertRedirect();

        $this->assertDatabaseHas('event_reviews', ['event_id' => self::OWN_EVENT, 'user_id' => $attendee->id, 'rating' => 5]);

        $this->actingAs($attendee)->get('/events/'.self::OWN_EVENT)
            ->assertOk()->assertSee('Best fry ever')->assertSee('5');
    }

    public function test_user_without_purchase_cannot_review(): void
    {
        $other = User::create(['name' => 'No Purchase', 'email' => 'nopurchase@test.dev', 'password' => bcrypt('x'), 'status' => 'active', 'email_verified_at' => now()]);

        $this->actingAs($other)->post('/events/'.self::OWN_EVENT.'/review', ['rating' => 1])
            ->assertSessionHasErrors('review');
        $this->assertDatabaseMissing('event_reviews', ['user_id' => $other->id]);
    }

    public function test_review_is_unique_per_user_and_editable(): void
    {
        $attendee = $this->user('attendee@islandevents.example');
        $this->paidOrder($attendee);

        $this->actingAs($attendee)->post('/events/'.self::OWN_EVENT.'/review', ['rating' => 2]);
        $this->actingAs($attendee)->post('/events/'.self::OWN_EVENT.'/review', ['rating' => 4, 'body' => 'Changed my mind']);

        $this->assertSame(1, EventReview::where('user_id', $attendee->id)->count());
        $this->assertSame(4, (int) EventReview::where('user_id', $attendee->id)->value('rating'));
    }

    public function test_host_can_hide_a_review(): void
    {
        $attendee = $this->user('attendee@islandevents.example');
        $host = $this->user('host@islandevents.example');
        $this->paidOrder($attendee);
        $this->actingAs($attendee)->post('/events/'.self::OWN_EVENT.'/review', ['rating' => 1, 'body' => 'TerribleEventXYZ review']);
        $review = EventReview::where('user_id', $attendee->id)->firstOrFail();

        $this->actingAs($host)->post('/host/events/'.self::OWN_EVENT."/reviews/{$review->id}/toggle")
            ->assertRedirect();
        $this->assertFalse($review->fresh()->is_visible);

        // Hidden reviews no longer count publicly for other viewers (the
        // author's own edit form may still prefill their review).
        $stranger = User::create(['name' => 'Viewer', 'email' => 'viewer-'.uniqid().'@test.dev', 'password' => bcrypt('x'), 'status' => 'active']);
        $this->actingAs($stranger)->get('/events/'.self::OWN_EVENT)->assertDontSee('TerribleEventXYZ review');
    }

    public function test_non_manager_cannot_moderate_reviews(): void
    {
        $attendee = $this->user('attendee@islandevents.example');
        $other = User::create(['name' => 'Stranger', 'email' => 'stranger@test.dev', 'password' => bcrypt('x'), 'status' => 'active', 'email_verified_at' => now()]);
        $this->paidOrder($attendee);
        $this->actingAs($attendee)->post('/events/'.self::OWN_EVENT.'/review', ['rating' => 3]);
        $review = EventReview::where('user_id', $attendee->id)->firstOrFail();

        // Non-managers get a 404 like every other managed-event page.
        $this->actingAs($other)->get('/host/events/'.self::OWN_EVENT.'/reviews')->assertNotFound();
        $this->actingAs($other)->post('/host/events/'.self::OWN_EVENT."/reviews/{$review->id}/toggle")->assertNotFound();
    }

    // ---------- Organizer follows ----------

    public function test_follow_toggle_creates_and_removes_follow(): void
    {
        $attendee = $this->user('attendee@islandevents.example');
        $event = Event::allTenants()->findOrFail(self::OWN_EVENT);

        $this->actingAs($attendee)->post("/organizers/{$event->organizer_id}/follow")->assertRedirect();
        $this->assertDatabaseHas('organizer_follows', ['user_id' => $attendee->id, 'organizer_id' => $event->organizer_id]);

        $this->actingAs($attendee)->post("/organizers/{$event->organizer_id}/follow")->assertRedirect();
        $this->assertSame(0, OrganizerFollow::where('user_id', $attendee->id)->count());
    }

    public function test_followed_organizer_publish_notifies_followers_respecting_preferences(): void
    {
        Notification::fake();
        $attendee = $this->user('attendee@islandevents.example');
        $event = Event::allTenants()->findOrFail(self::OWN_EVENT);
        OrganizerFollow::create(['user_id' => $attendee->id, 'organizer_id' => $event->organizer_id]);

        // Marketing off → the notification's via() returns no channels.
        AccountSettingsService::saveNotificationPreferences($attendee, ['marketing' => '0']);
        $notification = new OrganizerEventPublishedNotification($event);
        $this->assertSame([], $notification->via($attendee->fresh()));

        AccountSettingsService::saveNotificationPreferences($attendee, ['marketing' => '1']);
        $this->assertSame(['mail'], $notification->via($attendee->fresh()));
    }

    // ---------- Calendar feeds ----------

    public function test_organizer_calendar_feed_lists_published_events(): void
    {
        $event = Event::allTenants()->findOrFail(self::OWN_EVENT);

        $response = $this->get("/calendar/organizers/{$event->organizer_id}.ics");
        $response->assertOk()
            ->assertHeader('Content-Type', 'text/calendar; charset=utf-8')
            ->assertSee('BEGIN:VCALENDAR', false)
            ->assertSee('BEGIN:VEVENT', false);
    }

    public function test_my_events_feed_requires_login_and_lists_ticketed_events(): void
    {
        $this->get('/calendar/my-events.ics')->assertRedirect();

        $attendee = $this->user('attendee@islandevents.example');
        $this->paidOrder($attendee);

        $this->actingAs($attendee)->get('/calendar/my-events.ics')
            ->assertOk()->assertSee('BEGIN:VCALENDAR', false);
    }

    // ---------- Fundraising ----------

    public function test_fundraising_goal_persists_and_progress_shows_on_event_page(): void
    {
        $event = Event::allTenants()->findOrFail(self::OWN_EVENT);
        $event->fundraising_goal_minor = 50000;
        $event->fundraising_label = 'Community kitchen fund';
        $event->save();

        $attendee = $this->user('attendee@islandevents.example');
        $this->paidOrder($attendee);

        $this->actingAs($attendee)->get('/events/'.self::OWN_EVENT)
            ->assertOk()->assertSee('Community kitchen fund');
    }

    // ---------- Attendee directory ----------

    public function test_host_attendee_directory_lists_orders_and_filters(): void
    {
        $host = $this->user('host@islandevents.example');
        $attendee = $this->user('attendee@islandevents.example');
        $this->paidOrder($attendee);

        $this->actingAs($host)->get('/host/events/'.self::OWN_EVENT.'/attendees')
            ->assertOk()->assertSee($attendee->name);

        $this->actingAs($host)->get('/host/events/'.self::OWN_EVENT.'/attendees?q='.urlencode($attendee->email))
            ->assertOk()->assertSee($attendee->name);
    }

    public function test_non_manager_cannot_view_attendee_directory(): void
    {
        $other = User::create(['name' => 'Stranger', 'email' => 'stranger2@test.dev', 'password' => bcrypt('x'), 'status' => 'active', 'email_verified_at' => now()]);

        $this->actingAs($other)->get('/host/events/'.self::OWN_EVENT.'/attendees')->assertNotFound();
    }
}
