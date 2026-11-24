<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EventWorkerRole;
use App\Models\Event;
use App\Models\EventEmergencyAck;
use App\Models\EventEmergencyAnnouncement;
use App\Models\EventEmergencyProfile;
use App\Models\EventIncident;
use App\Models\EventWorkerAssignment;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Event Emergency Command Center: announcements, acknowledgements, incidents,
 * emergency profile and staff reporting — host-scoped and auditable.
 */
class EventEmergencyTest extends TestCase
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

    public function test_command_center_loads_for_the_event_host(): void
    {
        $this->actingAs($this->host())
            ->get('/host/events/'.self::EVENT.'/emergency')
            ->assertOk()
            ->assertSeeText('Emergency command center')
            ->assertSeeText('supplement')
            ->assertSeeText('Emergency contacts')
            ->assertSeeText('Incident log');
    }

    public function test_other_users_cannot_open_the_command_center(): void
    {
        $this->actingAs($this->user('attendee@islandevents.example'))
            ->get('/host/events/'.self::EVENT.'/emergency')
            ->assertNotFound();
    }

    public function test_host_issues_announcement_and_attendee_acknowledges_once(): void
    {
        $host = $this->host();
        $attendee = $this->user('attendee@islandevents.example');

        $this->actingAs($host)->post('/host/events/'.self::EVENT.'/emergency/announce', [
            'severity' => 'critical',
            'audience' => 'all',
            'title' => 'Evacuate via north gates',
            'message' => 'Follow staff instructions to the assembly point.',
        ])->assertRedirect();

        $announcement = EventEmergencyAnnouncement::where('event_id', self::EVENT)->firstOrFail();
        $this->assertSame('critical', $announcement->severity);
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'emergency_announcement_issued']);

        // Invalid severity is rejected.
        $this->actingAs($host)->post('/host/events/'.self::EVENT.'/emergency/announce', [
            'severity' => 'bogus', 'audience' => 'all', 'title' => 'x', 'message' => 'y',
        ])->assertSessionHasErrors('severity');

        // Attendee acknowledges; repeat ack does not duplicate.
        // The attendee must actually hold a ticket for this event.
        $eventModel = Event::allTenants()->findOrFail(self::EVENT);
        Order::allTenants()->create([
            'organizer_id' => $eventModel->organizer_id,
            'event_id' => $eventModel->id,
            'ticket_code' => 'TCK-EMG-'.uniqid(),
            'order_number' => 'ORD-EMG-'.uniqid(),
            'customer_name' => $attendee->name,
            'customer_phone' => '+1 876 555 0100',
            'email' => $attendee->email,
            'user_id' => $attendee->id,
            'method' => 'cash',
            'subtotal' => 1000,
            'total_amount' => 1000,
            'amount_paid' => 1000,
            'currency' => 'USD',
            'status' => 'paid',
            'fulfillment_status' => 'unprepared',
            'secure_ticket_token' => 'tok_emg_'.uniqid(),
        ]);

        // A signed-in user with no connection to the event cannot acknowledge.
        $this->actingAs($this->user('admin@islandevents.example'))
            ->post('/events/'.self::EVENT."/emergency/ack/{$announcement->id}")
            ->assertForbidden();

        $this->actingAs($attendee)->post('/events/'.self::EVENT."/emergency/ack/{$announcement->id}")->assertRedirect();
        $this->actingAs($attendee)->post('/events/'.self::EVENT."/emergency/ack/{$announcement->id}")->assertRedirect();
        $this->assertSame(1, EventEmergencyAck::where('announcement_id', $announcement->id)->where('user_id', $attendee->id)->count());

        // Announcements older than the 12-hour relevance window no longer surface.
        $announcement->forceFill(['created_at' => now()->subHours(13)])->save();
        $this->assertTrue(EventEmergencyAnnouncement::activeForEvent(self::EVENT)->isEmpty());
    }

    public function test_incidents_can_be_logged_and_resolved_by_the_host(): void
    {
        $host = $this->host();
        $url = '/host/events/'.self::EVENT.'/emergency/incidents';

        $this->actingAs($host)->post($url, [
            'type' => 'medical', 'severity' => 'critical',
            'location' => 'First aid tent', 'description' => 'Guest collapsed near stage.',
        ])->assertRedirect();

        $incident = EventIncident::where('event_id', self::EVENT)->firstOrFail();
        $this->assertSame('open', $incident->status);
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'event_incident_reported']);

        $this->actingAs($host)
            ->post('/host/events/'.self::EVENT."/emergency/incidents/{$incident->id}/resolve")
            ->assertRedirect();
        $this->assertSame('resolved', $incident->fresh()->status);
        $this->assertNotNull($incident->fresh()->resolved_at);
    }

    public function test_assigned_staff_can_report_incidents_but_attendees_cannot(): void
    {
        $attendee = $this->user('attendee@islandevents.example');
        $event = Event::allTenants()->findOrFail(self::EVENT);

        // Unassigned attendee is denied.
        $this->actingAs($attendee)
            ->post('/events/'.self::EVENT.'/emergency/report', [
                'type' => 'security', 'severity' => 'warning', 'description' => 'Nope.',
            ])->assertForbidden();

        EventWorkerAssignment::create([
            'organizer_id' => $event->organizer_id,
            'event_id' => $event->id,
            'user_id' => $attendee->id,
            'worker_role' => EventWorkerRole::TICKET_CHECKER->value,
            'status' => 'active',
            'is_active' => true,
            'starts_at' => now()->subHour(),
        ]);

        $this->actingAs($attendee)
            ->post('/events/'.self::EVENT.'/emergency/report', [
                'type' => 'lost_child', 'severity' => 'critical',
                'description' => 'Child separated from guardian near entrance.',
            ])->assertRedirect();

        $this->assertDatabaseHas('event_incidents', [
            'event_id' => self::EVENT, 'type' => 'lost_child', 'status' => 'open',
        ]);
    }

    public function test_emergency_profile_saves_contacts_assembly_and_plan(): void
    {
        $host = $this->host();
        $this->actingAs($host)->post('/host/events/'.self::EVENT.'/emergency/profile', [
            'contacts' => "Security Lead | Supervisor | +1 876 555 0100\nFirst Aid | Medic | +1 876 555 0101",
            'assembly_points' => "North gate car park\nHarbour side lawn",
            'plan' => 'Evacuate north first. Do not use lifts.',
        ])->assertRedirect();

        $profile = EventEmergencyProfile::where('event_id', self::EVENT)->firstOrFail();
        $this->assertCount(2, $profile->contacts);
        $this->assertSame('Security Lead', $profile->contacts[0]['name']);
        $this->assertCount(2, $profile->assembly_points);
        $this->assertStringContainsString('Evacuate north', $profile->plan);
    }
}
