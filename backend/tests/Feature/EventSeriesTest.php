<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventSeries;
use App\Models\MenuItem;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Models\UserRole;
use App\Services\EventSeriesService;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Recurring events: a host defines a schedule once and EventBite generates one draft per
 * occurrence. Covers the service math, generation, idempotency, authorization and cancel flow.
 */
class EventSeriesTest extends TestCase
{
    use RefreshDatabase;

    private const TEMPLATE = 'evt-kingston-harbour-fry'; // org-kingston-youth, managed by the demo host

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
        Event::allTenants()->where('status', '!=', 'published')->update(['status' => 'published']);
    }

    private function host()
    {
        return User::where('email', 'host@islandevents.example')->firstOrFail();
    }

    private function attendee()
    {
        return User::where('email', 'attendee@islandevents.example')->firstOrFail();
    }

    private function seriesPayload(array $overrides = []): array
    {
        return array_merge([
            'template_event_id' => self::TEMPLATE,
            'frequency' => 'weekly',
            'first_occurrence_date' => '2026-12-05',
            'occurrences_count' => 4,
        ], $overrides);
    }

    public function test_series_index_lists_series_and_pickable_templates_for_hosts(): void
    {
        $this->actingAs($this->host())
            ->get(route('event-series.index'))
            ->assertOk()
            ->assertViewIs('events.series')
            ->assertSee('Recurring Events');
    }

    public function test_guests_and_unrelated_users_cannot_manage_series(): void
    {
        $this->get(route('event-series.index'))->assertRedirect(route('login'));

        // An attendee manages no organizers: every series route is "not found".
        $this->actingAs($this->attendee())
            ->get(route('event-series.index'))
            ->assertOk() // index renders empty
            ->assertDontSee(self::TEMPLATE);

        $this->actingAs($this->attendee())
            ->post(route('event-series.store'), $this->seriesPayload())
            ->assertNotFound();
    }

    public function test_host_can_create_a_series_from_a_managed_event(): void
    {
        $response = $this->actingAs($this->host())
            ->post(route('event-series.store'), $this->seriesPayload(['title' => 'Harbour Fry Weekly']));

        $series = EventSeries::withoutGlobalScopes()->sole();
        $response->assertRedirect(route('event-series.show', $series));

        $this->assertSame('Harbour Fry Weekly', $series->title);
        $this->assertSame('weekly', $series->frequency);
        $this->assertSame('org-kingston-youth', $series->organizer_id);
        $this->assertSame(self::TEMPLATE, $series->template_event_id);
        $this->assertSame('active', $series->status);
    }

    public function test_store_validates_frequency_and_dates(): void
    {
        $this->actingAs($this->host())
            ->post(route('event-series.store'), $this->seriesPayload([
                'frequency' => 'hourly',
                'first_occurrence_date' => 'not-a-date',
            ]))
            ->assertSessionHasErrors(['frequency', 'first_occurrence_date']);
    }

    public function test_generate_creates_one_draft_per_occurrence_with_shifted_dates(): void
    {
        $series = $this->makeSeries();

        $this->actingAs($this->host())
            ->post(route('event-series.generate', $series))
            ->assertRedirect(route('event-series.show', $series));

        $occurrences = Event::withoutGlobalScopes()
            ->where('event_series_id', $series->id)
            ->orderBy('event_date_iso')
            ->get();

        $this->assertCount(4, $occurrences);
        $this->assertSame(
            ['2026-12-05', '2026-12-12', '2026-12-19', '2026-12-26'],
            $occurrences->pluck('event_date_iso')->map(fn ($d) => substr((string) $d, 0, 10))->all()
        );

        foreach ($occurrences as $occurrence) {
            $this->assertSame('draft', $occurrence->status);
            $this->assertSame('org-kingston-youth', $occurrence->organizer_id);
            $this->assertNotSame(self::TEMPLATE, $occurrence->id);
            $this->assertStringContainsString('2026-12', (string) $occurrence->slug);
        }

        // Slugs stay unique even though every occurrence clones the same title.
        $this->assertSame(4, $occurrences->pluck('slug')->unique()->count());
    }

    public function test_generate_is_idempotent_and_respects_end_date(): void
    {
        $series = $this->makeSeries(['occurrences_count' => 10, 'end_date' => '2026-12-26']);
        $service = app(EventSeriesService::class);

        // 10 requested but the end date caps it at 4 weekly dates.
        $this->assertSame(
            ['2026-12-05', '2026-12-12', '2026-12-19', '2026-12-26'],
            $service->occurrenceDates($series)
        );

        $first = $service->generate($series);
        $this->assertSame(4, $first['created']);

        $second = $service->generate($series);
        $this->assertSame(0, $second['created']);
        $this->assertSame(4, $second['skipped']);
    }

    public function test_menu_items_are_cloned_onto_each_occurrence(): void
    {
        $template = Event::allTenants()->findOrFail(self::TEMPLATE);
        if (! $template->menuItems()->withoutGlobalScopes()->exists()) {
            MenuItem::allTenants()->create([
                'organizer_id' => $template->organizer_id, 'event_id' => $template->id, 'name' => 'Series Test Plate',
                'category' => 'Mains', 'pricing_type' => 'fixed', 'price_jmd' => 1200,
                'available_stock' => 20, 'is_active' => true,
            ]);
        }

        $series = $this->makeSeries(['occurrences_count' => 2]);
        app(EventSeriesService::class)->generate($series);

        $occurrences = Event::withoutGlobalScopes()->where('event_series_id', $series->id)->get();
        foreach ($occurrences as $occurrence) {
            $this->assertSame(
                $template->menuItems()->withoutGlobalScopes()->count(),
                $occurrence->menuItems()->withoutGlobalScopes()->count()
            );
        }
    }

    public function test_cancelling_a_series_cancels_unpublished_occurrences_only(): void
    {
        $series = $this->makeSeries(['occurrences_count' => 3]);
        $service = app(EventSeriesService::class);
        $service->generate($series);

        // Publish one occurrence; it must survive the series cancellation.
        $occurrences = Event::withoutGlobalScopes()->where('event_series_id', $series->id)->orderBy('event_date_iso')->get();
        $published = $occurrences->first();
        $published->update(['status' => 'published']);

        $this->actingAs($this->host())
            ->post(route('event-series.update-status', $series), ['status' => 'cancelled'])
            ->assertRedirect();

        $this->assertSame('cancelled', $series->fresh()->status);
        $this->assertSame('published', $published->fresh()->status);
        $this->assertSame(
            'cancelled',
            Event::withoutGlobalScopes()->where('event_series_id', $series->id)->whereKeyNot($published->id)->first()->status
        );
    }

    public function test_paused_series_cannot_generate(): void
    {
        $series = $this->makeSeries();
        app(EventSeriesService::class)->setStatus($series, 'paused');

        $this->actingAs($this->host())
            ->post(route('event-series.generate', $series))
            ->assertStatus(422);
    }

    public function test_other_hosts_cannot_see_or_touch_a_series(): void
    {
        $series = $this->makeSeries();

        // A host of a different organizer gets 404 everywhere.
        $other = User::create([
            'name' => 'Other Host', 'email' => 'other-host@example.com',
            'password' => bcrypt('password'), 'status' => 'active',
        ]);
        UserRole::create(['user_id' => $other->id, 'role' => 'event_host', 'is_active' => true, 'assigned_at' => now()]);
        OrganizerUser::create([
            'organizer_id' => 'org-negril-sunset', 'user_id' => $other->id,
            'role' => 'event_owner', 'is_active' => true,
        ]);

        $this->actingAs($other)->get(route('event-series.show', $series))->assertNotFound();
        $this->actingAs($other)->post(route('event-series.generate', $series))->assertNotFound();
        $this->actingAs($other)->post(route('event-series.update-status', $series), ['status' => 'cancelled'])->assertNotFound();
    }

    private function makeSeries(array $overrides = []): EventSeries
    {
        $response = $this->actingAs($this->host())
            ->post(route('event-series.store'), $this->seriesPayload($overrides));
        $response->assertRedirect();

        return EventSeries::withoutGlobalScopes()->latest()->firstOrFail();
    }
}
