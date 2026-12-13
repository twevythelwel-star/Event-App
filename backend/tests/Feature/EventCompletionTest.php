<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EventLifecycle;
use App\Models\Event;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Events\EventSchedule;
use App\Support\EventListing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The event lifecycle (decision 0012): the scheduler completes a published event once its resolved end has passed,
 * never because it started, and leaves drafts, unpublished and cancelled events alone; a host completes a started
 * event by hand. Completion closes ordering, keeps the status "published" and is audited once.
 */
class EventCompletionTest extends TestCase
{
    use RefreshDatabase;

    private const TIMEZONE = 'America/New_York';

    private Organizer $organizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organizer = Organizer::create(['name' => 'Harbour Fry Club', 'slug' => 'harbour-fry-club']);
    }

    /**
     * A published event whose starts_at / ends_at come from EventSchedule, as the event editor saves them.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function event(string $date, string $start, ?string $end, array $attributes = []): Event
    {
        $schedule = EventSchedule::resolve(['event_date_iso' => $date, 'start_time' => $start, 'end_time' => $end], self::TIMEZONE);

        return Event::factory()->published()->create($schedule + $attributes + [
            'organizer_id' => $this->organizer->id, 'event_date_iso' => $date, 'timezone' => self::TIMEZONE, 'is_ordering_open' => true,
        ]);
    }

    private function at(string $localDateTime): void
    {
        $this->travelTo(Carbon::parse($localDateTime, self::TIMEZONE));
    }

    private function host(): User
    {
        $user = User::create(['name' => 'Host', 'email' => 'host@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        UserRole::create(['user_id' => $user->id, 'role' => 'event_host', 'is_active' => true, 'assigned_at' => now()]);
        OrganizerUser::create(['organizer_id' => $this->organizer->id, 'user_id' => $user->id, 'role' => 'event_owner', 'is_active' => true]);

        return $user;
    }

    public function test_an_event_is_completed_once_its_end_passes_and_a_second_run_changes_nothing(): void
    {
        $event = $this->event('2026-12-12', '18:00', '22:00');

        $this->at('2026-12-12 22:01');
        $this->artisan('events:complete-ended')->expectsOutput('Completed 1 ended event(s).')->assertSuccessful();
        $this->artisan('events:complete-ended')->expectsOutput('Completed 0 ended event(s).')->assertSuccessful();

        $event->refresh();
        $this->assertNotNull($event->completed_at);
        $this->assertSame('published', $event->status);
        $this->assertFalse($event->is_ordering_open);
        $this->assertFalse($event->isOrderingAllowed());
        $this->assertSame(EventLifecycle::COMPLETED, EventLifecycle::of($event));
        $audit = SecurityAuditLog::where('action', 'event_completed')->where('target_id', $event->id)->sole();
        $this->assertSame('system', $audit->actor_role);
    }

    public function test_an_event_that_has_started_but_not_ended_is_live_and_not_completed(): void
    {
        $event = $this->event('2026-12-12', '18:00', '22:00');

        $this->at('2026-12-12 21:59');
        $this->artisan('events:complete-ended')->assertSuccessful();

        $event->refresh();
        $this->assertNull($event->completed_at);
        $this->assertTrue($event->is_ordering_open);
        $this->assertSame(EventLifecycle::LIVE, EventLifecycle::of($event));
    }

    public function test_an_event_that_ends_after_midnight_is_completed_the_next_morning_not_at_midnight(): void
    {
        $event = $this->event('2026-12-12', '21:00', '02:00');

        $this->at('2026-12-13 01:59');
        $this->artisan('events:complete-ended')->assertSuccessful();
        $this->assertNull($event->fresh()->completed_at);
        $this->assertSame(EventLifecycle::LIVE, EventLifecycle::of($event->fresh()));

        $this->at('2026-12-13 02:00');
        $this->artisan('events:complete-ended')->assertSuccessful();
        $this->assertNotNull($event->fresh()->completed_at);
    }

    public function test_a_row_without_stored_instants_is_read_through_the_event_schedule(): void
    {
        $event = $this->event('2026-12-12', '21:00', '02:00');
        $event->forceFill(['starts_at' => null, 'ends_at' => null, 'start_time' => '21:00', 'end_time' => '02:00'])->save();

        $this->at('2026-12-13 01:30');
        $this->artisan('events:complete-ended')->assertSuccessful();
        $this->assertNull($event->fresh()->completed_at);

        $this->at('2026-12-13 02:05');
        $this->artisan('events:complete-ended')->assertSuccessful();
        $this->assertNotNull($event->fresh()->completed_at);
    }

    public function test_an_event_without_an_end_time_is_never_completed_because_it_started(): void
    {
        $event = $this->event('2026-12-12', '18:00', null);

        $this->at('2026-12-20 12:00');
        $this->artisan('events:complete-ended')->assertSuccessful();

        $this->assertNull($event->fresh()->completed_at);
        $this->assertSame(EventLifecycle::LIVE, EventLifecycle::of($event->fresh()));
    }

    public function test_draft_unpublished_and_cancelled_events_are_never_completed_automatically(): void
    {
        $events = collect(['draft', 'unpublished', 'cancelled'])->mapWithKeys(fn (string $status) => [
            $status => $this->event('2026-12-12', '18:00', '22:00', ['status' => $status]),
        ]);

        $this->at('2026-12-14 12:00');
        $this->artisan('events:complete-ended')->expectsOutput('Completed 0 ended event(s).')->assertSuccessful();

        foreach ($events as $status => $event) {
            $this->assertNull($event->fresh()->completed_at, "a {$status} event was completed");
            $this->assertSame($status, $event->fresh()->status);
        }
        $this->assertSame(EventLifecycle::DRAFT, EventLifecycle::of($events['draft']));
        $this->assertSame(EventLifecycle::CANCELLED, EventLifecycle::of($events['cancelled']));
        $this->assertSame(0, SecurityAuditLog::where('action', 'event_completed')->count());
    }

    public function test_an_upcoming_event_is_upcoming(): void
    {
        $event = $this->event('2026-12-12', '18:00', '22:00');

        $this->at('2026-12-12 17:59');

        $this->assertSame(EventLifecycle::UPCOMING, EventLifecycle::of($event));
    }

    public function test_a_host_marks_a_live_event_completed_and_it_stays_closed(): void
    {
        $host = $this->host();
        $event = $this->event('2026-12-12', '18:00', null);
        $this->at('2026-12-12 20:00');

        $this->actingAs($host)->get(route('events.edit', $event->id))->assertOk()->assertSee('Mark this event completed');
        $this->actingAs($host)->post(route('events.complete', $event->id), ['reason' => 'Rained out after the first hour'])
            ->assertRedirect()->assertSessionHas('status');

        $event->refresh();
        $this->assertNotNull($event->completed_at);
        $this->assertFalse($event->is_ordering_open);
        $this->assertTrue(EventListing::hasEnded($event));
        $audit = SecurityAuditLog::where('action', 'event_completed')->where('target_id', $event->id)->sole();
        $this->assertSame($host->id, $audit->user_id);
        $this->assertStringContainsString('Rained out after the first hour', $audit->details);

        // Completed events take no more orders, cannot be completed twice, and no longer offer the action.
        $this->actingAs($host)->post(route('events.toggle-ordering', $event->id))->assertSessionHas('error');
        $this->assertFalse($event->fresh()->is_ordering_open);
        $this->actingAs($host)->post(route('events.complete', $event->id))->assertSessionHas('error');
        $this->assertSame(1, SecurityAuditLog::where('action', 'event_completed')->count());
        $this->actingAs($host)->get(route('events.edit', $event->id))->assertOk()->assertDontSee('Mark this event completed');
    }

    public function test_a_host_cannot_complete_an_event_that_has_not_started_or_is_not_published(): void
    {
        $host = $this->host();
        $upcoming = $this->event('2026-12-12', '18:00', '22:00');
        $draft = $this->event('2026-12-11', '18:00', null, ['status' => 'draft']);
        $cancelled = $this->event('2026-12-11', '18:00', null, ['status' => 'cancelled']);
        $this->at('2026-12-12 17:00');

        foreach ([$upcoming, $draft, $cancelled] as $event) {
            $this->actingAs($host)->post(route('events.complete', $event->id))->assertSessionHas('error');
            $this->assertNull($event->fresh()->completed_at);
        }
        $this->assertSame(0, SecurityAuditLog::where('action', 'event_completed')->count());
    }
}
