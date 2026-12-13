<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EventLifecycle;
use App\Models\Event;
use App\Models\Organizer;
use App\Services\Events\EventPurchaseEligibility;
use App\Services\Events\EventSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Past events stay discoverable (decision 0013): the homepage's "Recently happened" rail, the Past events tab of
 * /events with its search and category filters, the host's profile and the event's own page. Each shows them as
 * "Past event". "Past" is EventLifecycle::hasEnded, so an event running past midnight is not past at midnight.
 */
class PastEventsDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private const TIMEZONE = 'America/New_York';

    private Organizer $organizer;

    private Event $past;

    private Event $upcoming;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-12 12:00', self::TIMEZONE));
        $this->organizer = Organizer::create(['name' => 'Harbour Fry Club', 'slug' => 'harbour-fry-club', 'status' => 'active']);
        $this->past = $this->event('Harbour Lights Fish Fry', '2026-12-05', '17:00', '22:00', ['category' => 'Food']);
        $this->upcoming = $this->event('Winter Reggae Night', '2026-12-19', '20:00', '23:00', ['category' => 'Music']);
    }

    /** @param array<string, mixed> $attributes */
    private function event(string $title, string $date, string $start, string $end, array $attributes = []): Event
    {
        $schedule = EventSchedule::resolve(['event_date_iso' => $date, 'start_time' => $start, 'end_time' => $end], self::TIMEZONE);

        return Event::factory()->published()->create($schedule + $attributes + [
            'organizer_id' => $this->organizer->id, 'title' => $title, 'event_date_iso' => $date, 'timezone' => self::TIMEZONE,
            'organizer_name' => 'Harbour Fry Club',
        ]);
    }

    public function test_the_homepage_shows_recent_past_events_and_links_to_the_past_tab(): void
    {
        $this->get(route('home'))->assertOk()
            ->assertSee('Recently happened')
            ->assertSee('Harbour Lights Fish Fry')
            ->assertSee('PAST EVENT')
            ->assertSee(route('events.index', ['when' => 'past']), false);
    }

    public function test_the_past_tab_lists_ended_events_and_the_upcoming_tab_does_not(): void
    {
        $this->get(route('events.index', ['when' => 'past']))->assertOk()
            ->assertSee('Past Events')
            ->assertSee('Harbour Lights Fish Fry')
            ->assertSee('Past event')
            ->assertDontSee('Winter Reggae Night');

        $this->get(route('events.index'))->assertOk()
            ->assertSee('Winter Reggae Night')
            ->assertDontSee('Harbour Lights Fish Fry')
            ->assertSee(route('events.index', ['when' => 'past']), false);
    }

    public function test_all_events_includes_past_and_future_with_lifecycle_badges(): void
    {
        $closedFuture = $this->event('Closed Winter Tasting', '2026-12-20', '18:00', '21:00', [
            'category' => 'Food',
            'is_ordering_open' => false,
        ]);

        $this->get(route('events.index', ['when' => 'all']))->assertOk()
            ->assertSee('Harbour Lights Fish Fry')
            ->assertSee('Winter Reggae Night')
            ->assertSee($closedFuture->title)
            ->assertSee('PAST EVENT')
            ->assertSee('CLOSED');
    }

    public function test_the_2027_view_only_shows_events_in_that_year(): void
    {
        $this->event('New Year Supper', '2027-01-05', '18:00', '21:00');
        $this->event('Winter 2028 Supper', '2028-01-05', '18:00', '21:00');

        $this->get(route('events.index', [
            'when' => '2027',
            'from' => '2027-01-01',
            'to' => '2027-12-31',
        ]))->assertOk()
            ->assertSee('New Year Supper')
            ->assertDontSee('Winter 2028 Supper');
    }

    public function test_search_finds_past_events_by_text(): void
    {
        $this->event('Kingston Jerk Cook-off', '2026-11-28', '12:00', '18:00');

        $this->get(route('events.index', ['when' => 'past', 'q' => 'jerk']))->assertOk()
            ->assertSee('Kingston Jerk Cook-off')
            ->assertDontSee('Harbour Lights Fish Fry');
    }

    public function test_category_listings_include_past_events_of_that_category(): void
    {
        $this->event('Dancehall Throwback', '2026-11-30', '20:00', '23:00', ['category' => 'Music']);

        $this->get(route('events.index', ['when' => 'past', 'category' => 'music']))->assertOk()
            ->assertSee('Dancehall Throwback')
            ->assertDontSee('Harbour Lights Fish Fry');
        $this->get(route('events.index', ['when' => 'past', 'bucket' => 'food']))->assertOk()
            ->assertSee('Harbour Lights Fish Fry')
            ->assertDontSee('Dancehall Throwback');
    }

    public function test_the_host_profile_lists_past_events_marked_as_past(): void
    {
        $this->get(route('organizers.show', $this->organizer->slug))->assertOk()
            ->assertSeeInOrder(['Past events', 'Past event', 'Harbour Lights Fish Fry']);
    }

    public function test_a_past_event_keeps_its_page_at_the_same_address_after_it_is_completed(): void
    {
        $this->artisan('events:complete-ended')->assertSuccessful();

        $this->assertNotNull($this->past->fresh()->completed_at);
        $this->get('/events/'.$this->past->id)->assertOk()
            ->assertSee('Harbour Lights Fish Fry')
            ->assertSee('Past event');
    }

    public function test_an_event_running_past_midnight_is_still_upcoming_until_it_ends(): void
    {
        $late = $this->event('Midnight Sound Clash', '2026-12-12', '21:00', '02:00');

        $this->travelTo(Carbon::parse('2026-12-13 00:30', self::TIMEZONE));
        $this->get(route('events.index'))->assertOk()->assertSee('Midnight Sound Clash');
        $this->get(route('events.index', ['when' => 'past']))->assertOk()->assertDontSee('Midnight Sound Clash');

        $this->travelTo(Carbon::parse('2026-12-13 02:30', self::TIMEZONE));
        $this->get(route('events.index', ['when' => 'past']))->assertOk()->assertSee('Midnight Sound Clash');
        $this->assertNotNull($late->fresh());
    }

    public function test_a_multi_day_event_without_a_stored_end_is_not_past_or_closed_before_its_last_day(): void
    {
        $festival = Event::factory()->published()->create([
            'organizer_id' => $this->organizer->id, 'title' => 'Three Day Jerk Festival', 'timezone' => self::TIMEZONE,
            'event_date_iso' => '2026-12-11', 'end_date_iso' => '2026-12-13', 'starts_at' => null, 'ends_at' => null,
            'start_time' => null, 'end_time' => null,
        ]);

        $this->assertFalse(EventLifecycle::hasEnded($festival));
        $this->assertFalse(EventPurchaseEligibility::isClosed($festival));

        $this->travelTo(Carbon::parse('2026-12-14 09:00', self::TIMEZONE));
        $this->assertTrue(EventLifecycle::hasEnded($festival->fresh()));
        $this->assertTrue(EventPurchaseEligibility::isClosed($festival->fresh()));
    }
}
