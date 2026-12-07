<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Models\Event;
use App\Support\Ics;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Public "add to calendar" for events: .ics download plus Google/Outlook deep links.
 * Only published, non-private events expose calendar links.
 */
class CalendarIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT = 'evt-kingston-harbour-fry';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
        Event::allTenants()->where('status', '!=', 'published')->update(['status' => 'published']);
    }

    private function event(): Event
    {
        return Event::allTenants()->findOrFail(self::EVENT);
    }

    public function test_ics_download_is_a_valid_calendar_for_a_published_event(): void
    {
        $event = $this->event();

        $response = $this->get(route('events.calendar.ics', $event->id));

        $response->assertOk()
            ->assertHeader('Content-Type', 'text/calendar; charset=utf-8')
            ->assertDownload();

        $body = $response->getContent();
        $this->assertStringContainsString('BEGIN:VCALENDAR', $body);
        $this->assertStringContainsString('BEGIN:VEVENT', $body);
        $this->assertStringContainsString('SUMMARY:'.Ics::escape((string) $event->title), $body);
        $this->assertStringContainsString('URL:'.route('events.show', $event->id), $body);
        $this->assertStringContainsString('END:VCALENDAR', $body);
    }

    public function test_google_link_redirects_to_a_prefilled_template(): void
    {
        $event = $this->event();

        $response = $this->get(route('events.calendar.google', $event->id));

        $response->assertRedirect();
        $target = $response->headers->get('Location');
        $this->assertStringStartsWith('https://calendar.google.com/calendar/render?', $target);
        $this->assertStringContainsString('action=TEMPLATE', $target);
        $this->assertStringContainsString('text=', $target);
        $this->assertStringContainsString('dates=', $target);
    }

    public function test_outlook_link_redirects_to_a_prefilled_compose(): void
    {
        $event = $this->event();

        $response = $this->get(route('events.calendar.outlook', $event->id));

        $response->assertRedirect();
        $target = $response->headers->get('Location');
        $this->assertStringStartsWith('https://outlook.live.com/calendar/0/deeplink/compose?', $target);
        $this->assertStringContainsString('subject=', $target);
        $this->assertStringContainsString('startdt=', $target);
    }

    public function test_unpublished_and_private_events_have_no_calendar(): void
    {
        $event = $this->event();

        $event->update(['status' => 'draft']);
        $this->get(route('events.calendar.ics', $event->id))->assertNotFound();
        $this->get(route('events.calendar.google', $event->id))->assertNotFound();

        $event->update(['status' => 'published', 'visibility' => 'private']);
        $this->get(route('events.calendar.ics', $event->id))->assertNotFound();
        $this->get(route('events.calendar.outlook', $event->id))->assertNotFound();
    }

    public function test_unknown_event_is_not_found(): void
    {
        $this->get(route('events.calendar.ics', 'evt-does-not-exist'))->assertNotFound();
    }

    public function test_event_page_links_to_all_three_calendar_targets(): void
    {
        $event = $this->event();

        $this->get(route('events.show', $event->id))
            ->assertOk()
            ->assertSee(route('events.calendar.google', $event->id), false)
            ->assertSee(route('events.calendar.outlook', $event->id), false)
            ->assertSee(route('events.calendar.ics', $event->id), false);
    }
}
