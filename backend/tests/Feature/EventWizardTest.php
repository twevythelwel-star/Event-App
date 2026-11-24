<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use App\Services\Compliance\EventComplianceService;
use App\Services\EventWizardService;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The simple event-creation wizard: who may open it, what it renders, the live
 * progress endpoint, starter templates, and that its form posts to the same
 * events.store pipeline as the full studio (drafts, compliance, ticket tiers).
 *
 * Progressive disclosure on the studio form itself (collapsible compliance group,
 * section status chips, tooltips) is asserted here too since it ships together.
 */
class EventWizardTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
        $this->host = User::where('email', 'host@islandevents.example')->firstOrFail();
    }

    private function attendee(): User
    {
        return User::where('email', 'attendee@islandevents.example')->firstOrFail();
    }

    public function test_wizard_page_renders_all_steps_templates_and_declarations_for_hosts(): void
    {
        $this->actingAs($this->host)->get(route('events.create.wizard'))
            ->assertOk()
            ->assertSee('Simple event setup')
            ->assertSee('The basics')
            ->assertSee('When & where')
            ->assertSee('How guests reach you')
            ->assertSee('Tickets')
            ->assertSee('Legal confirmations')
            ->assertSee('Review & publish')
            ->assertSee('Community gathering')
            ->assertSee('Food event')
            ->assertSee('Workshop or class')
            ->assertSee('Music or entertainment night')
            // The compliance declarations the server requires are all on the page.
            ->assertSee('data-decl-box', false)
            ->assertSee('name="compliance_jurisdiction_county"', false);
    }

    public function test_wizard_requires_host_privileges(): void
    {
        $this->actingAs($this->attendee())->get(route('events.create.wizard'))
            ->assertRedirect(route('host.apply'));

        $this->get(route('events.create.wizard'))->assertRedirect();
    }

    public function test_template_query_prefills_the_form_server_side(): void
    {
        $this->actingAs($this->host)->get(route('events.create.wizard', ['template' => 'food-event']))
            ->assertOk()
            ->assertSee('value="Food"', false)
            ->assertSee('Tasting entry');

        // An unknown template falls back to the blank form rather than erroring.
        $this->actingAs($this->host)->get(route('events.create.wizard', ['template' => 'nope']))->assertOk();
    }

    public function test_progress_endpoint_reports_step_completion(): void
    {
        $this->actingAs($this->host)->postJson(route('events.create.wizard.progress'), [
            'title' => 'Night Market',
            'category' => 'Market',
        ])->assertOk()->assertJsonStructure(['steps', 'percent']);

        $this->actingAs($this->attendee())->postJson(route('events.create.wizard.progress'), [])->assertForbidden();
        $this->postJson(route('events.create.wizard.progress'), [])->assertForbidden();
    }

    public function test_wizard_form_payload_creates_a_draft_through_events_store(): void
    {
        $response = $this->actingAs($this->host)->post(route('events.store'), [
            'title' => 'Wizard Made Event',
            'description' => 'Created through the simple setup wizard.',
            'category' => 'Community',
            'event_date_iso' => now()->addMonth()->toDateString(),
            'start_time' => '18:00', 'end_time' => '22:00',
            'timezone' => 'America/New_York',
            'venue_name' => 'Riverside Hall', 'street_address' => '12 River Rd',
            'city' => 'Miami', 'state_code' => 'FL', 'zip_code' => '33132', 'country_code' => 'US',
            'organizer_name' => 'Kingston Youth Collective', 'organizer_phone' => '+1 305 555 0142',
            'status' => 'draft',
            'ticket_tiers_submitted' => '1',
            'ticket_tiers' => [
                ['name' => 'General admission', 'price' => '10.00', 'available_stock' => 50, 'max_per_customer' => 4,
                    'category' => 'General Admission', 'description' => 'Entry'],
            ],
            'creation_key' => (string) Str::uuid(),
        ] + $this->eventComplianceFields() + $this->eventArrangementFields());

        $event = Event::withoutGlobalScopes()->where('title', 'Wizard Made Event')->firstOrFail();
        $response->assertRedirect(route('events.edit', $event->id));
        $this->assertSame('draft', $event->status);
        $this->assertCount(1, $event->ticket_tiers ?? []);
    }

    public function test_store_rejects_wizard_payload_without_compliance_declarations(): void
    {
        $this->actingAs($this->host)->post(route('events.store'), [
            'title' => 'No Declarations Event', 'status' => 'draft',
            'creation_key' => (string) Str::uuid(),
        ])->assertSessionHasErrors('compliance');

        $this->assertSame(0, Event::withoutGlobalScopes()->where('title', 'No Declarations Event')->count());
    }

    public function test_studio_form_uses_progressive_disclosure(): void
    {
        $this->actingAs($this->host)->get(route('events.create'))
            ->assertOk()
            ->assertSee('Legal, compliance & requirements')
            ->assertSee('Show advanced options')
            ->assertSee('eb-progressive', false)
            ->assertSee('data-advanced-toggle', false)
            ->assertSee('Simple setup');
    }

    public function test_studio_form_opens_advanced_section_when_compliance_has_errors(): void
    {
        // Post an invalid store request, then reopen the create form: old input keeps
        // the compliance errors, which must auto-open the collapsed section.
        // A declaration that fails boolean validation lands in the collapsed group,
        // so the group must render expanded when the form comes back with errors.
        $this->actingAs($this->host)
            ->from(route('events.create'))
            ->followingRedirects()
            ->post(route('events.store'), [
                'title' => 'Bad Declaration Event', 'status' => 'draft',
                'creation_key' => (string) Str::uuid(),
                'decl_food_safety_laws' => 'not-a-boolean',
            ])
            ->assertOk()
            ->assertSee('id="studio-advanced-compliance" open', false);
    }

    public function test_host_dashboard_shows_onboarding_checklist(): void
    {
        $this->actingAs($this->host)->get(route('host.dashboard'))
            ->assertOk()
            ->assertSee('Getting started')
            ->assertSee('Publish your first event')
            ->assertSee(route('events.create.wizard'), false);
    }

    public function test_wizard_service_step_and_template_definitions_are_consistent(): void
    {
        $service = app(EventWizardService::class);
        $steps = $service->steps();

        $this->assertCount(6, $steps);
        $this->assertSame([1, 2, 3, 4, 5, 6], array_column($steps, 'number'));
        $this->assertSame('review', end($steps)['key']);

        $templates = $service->templates();
        $this->assertArrayHasKey('blank', $templates);
        foreach ($templates as $key => $template) {
            $this->assertNotEmpty($template['label']);
            $this->assertIsArray($template['fields']);
        }

        // Completion: an empty submission completes nothing; a full basics+location
        // submission moves those steps to complete.
        $empty = $service->completion([]);
        $this->assertSame(0, $empty['percent']);

        $partial = $service->completion([
            'title' => 'Night Market', 'category' => 'Market',
            'event_date_iso' => '2027-01-01', 'venue_name' => 'Old Town', 'street_address' => '1 Main St',
            'city' => 'Miami', 'state_code' => 'FL', 'zip_code' => '33101',
            'organizer_name' => 'Host', 'organizer_phone' => '3055550100',
            'currency' => 'USD',
            'ticket_tiers' => [['name' => 'GA', 'price' => '10']],
            'compliance_jurisdiction_county' => 'Miami-Dade',
            'compliance_jurisdiction_municipality' => 'Miami',
        ] + array_fill_keys(EventComplianceService::fieldNames(), '1'));
        $this->assertSame('complete', $partial['steps']['basics']);
        $this->assertSame('complete', $partial['steps']['when-where']);
        $this->assertSame('complete', $partial['steps']['contact']);
        $this->assertSame('complete', $partial['steps']['tickets']);
        $this->assertSame('complete', $partial['steps']['compliance']);
        $this->assertSame(100, $partial['percent']);
    }
}
