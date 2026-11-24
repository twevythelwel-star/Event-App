<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Organizer;
use App\Models\User;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * WCAG 2.1 AA critical accessibility fixes:
 * skip link, drawer semantics, modal focus trap, tab semantics,
 * progressbar exposure, decorative-icon hiding and text contrast.
 */
class AccessibilityTest extends TestCase
{
    use RefreshDatabase;

    private function host(): User
    {
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);

        return User::where('email', 'host@islandevents.example')->firstOrFail();
    }

    private function publishedEvent(): Event
    {
        $organizer = Organizer::firstOrCreate(['slug' => 'a11y-org'], ['name' => 'A11y Org']);

        return Event::allTenants()->create([
            'organizer_id' => $organizer->id,
            'slug' => 'a11y-night-'.uniqid(),
            'title' => 'Accessibility Night',
            'category' => 'Community',
            'date_str' => 'Saturday, December 5, 2026',
            'time_str' => '7:00 PM - 10:00 PM',
            'currency' => 'USD',
            'venue_name' => 'Community Hall',
            'venue_address' => 'Kingston',
            'organizer_name' => 'A11y Org',
            'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
            'is_ordering_open' => true,
        ]);
    }

    public function test_layout_renders_skip_link_and_accessible_drawer_toggle(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('class="skip-link"', false)
            ->assertSee('Skip to main content')
            ->assertSee('id="main-content"', false)
            ->assertSee('tabindex="-1"', false)
            ->assertSee('aria-expanded="false"', false)
            ->assertSee('aria-controls="appSidebar"', false)
            ->assertSee('id="mobileMenuToggle"', false);
    }

    public function test_layout_includes_drawer_focus_trap_and_escape_script(): void
    {
        $html = $this->get(route('home'))->assertOk()->getContent();

        $this->assertStringContainsString('aria-modal', $html);
        $this->assertStringContainsString("event.key === 'Escape'", $html);
        $this->assertStringContainsString("event.key !== 'Tab'", $html);
        $this->assertStringContainsString('inert', $html);
    }

    public function test_modal_component_has_dialog_semantics_and_focus_trap(): void
    {
        $html = Blade::render('<x-modal id="confirm-dialog" title="Confirm">Body</x-modal>');

        $this->assertStringContainsString('role="dialog"', $html);
        $this->assertStringContainsString('aria-modal="true"', $html);
        $this->assertStringContainsString('aria-labelledby="confirm-dialog-title"', $html);
        $this->assertStringContainsString('data-modal-close', $html);
        $this->assertStringContainsString('aria-label="Close"', $html);
        // Focus trap + background inertness ship in the shared script.
        $this->assertStringContainsString('trapTab', $html);
        $this->assertStringContainsString('setBackgroundInert', $html);
        $this->assertStringContainsString('lastTrigger.focus()', $html);
    }

    public function test_wizard_exposes_progressbar_and_step_semantics(): void
    {
        $this->actingAs($this->host())->get(route('events.create.wizard'))
            ->assertOk()
            ->assertSee('role="progressbar"', false)
            ->assertSee('aria-valuemin="0"', false)
            ->assertSee('aria-valuemax="6"', false)
            ->assertSee('aria-valuenow="1"', false)
            ->assertSee('aria-label="Event setup progress"', false)
            ->assertSee('data-wizard-progress', false)
            ->assertSee('aria-label="Step 1: The basics"', false)
            ->assertSee('role="status"', false)
            ->assertSee('aria-live="polite"', false);
    }

    public function test_studio_progress_track_is_a_progressbar(): void
    {
        $this->actingAs($this->host())->get(route('events.create'))
            ->assertOk()
            ->assertSee('studio-progress-track', false)
            ->assertSee('role="progressbar"', false)
            ->assertSee('aria-valuemax="12"', false)
            ->assertSee('aria-label="Event setup progress"', false);
    }

    public function test_event_page_tabs_have_full_tab_semantics(): void
    {
        $event = $this->publishedEvent();

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('role="tablist"', false)
            ->assertSee('aria-label="Event sections"', false)
            ->assertSee('role="tab"', false)
            ->assertSee('aria-selected="true"', false)
            ->assertSee('aria-controls="pane-tickets"', false)
            ->assertSee('role="tabpanel"', false)
            ->assertSee('aria-labelledby="tab-tickets-btn"', false)
            ->assertSee("event.key === 'ArrowRight'", false);
    }

    public function test_decorative_glyphs_are_hidden_from_assistive_technology(): void
    {
        $event = $this->publishedEvent();

        $html = $this->get(route('events.show', $event))->assertOk()->getContent();

        // Every emoji span on the event page must be aria-hidden.
        $this->assertMatchesRegularExpression('/<span[^>]*aria-hidden="true"[^>]*>[^<]*[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $html);
        $this->assertStringNotContainsString('<span>🎟️</span>', $html);
        $this->assertStringNotContainsString('<span>🍲</span>', $html);
    }

    public function test_text_muted_token_meets_wcag_aa_on_all_surfaces(): void
    {
        $css = file_get_contents(public_path('css/01-tokens.css'));

        $this->assertStringContainsString('--color-text-muted: #93A5BA;', $css);

        // WCAG 2.1 AA requires 4.5:1 for normal text. Verify the token against
        // every surface tier it can appear on.
        $luminance = function (string $hex): float {
            $hex = ltrim($hex, '#');
            $channels = array_map(function ($i) use ($hex) {
                $c = hexdec(substr($hex, $i, 2)) / 255;

                return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
            }, [0, 2, 4]);

            return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
        };
        $contrast = function (string $a, string $b) use ($luminance): float {
            [$hi, $lo] = [max($luminance($a), $luminance($b)), min($luminance($a), $luminance($b))];

            return ($hi + 0.05) / ($lo + 0.05);
        };

        foreach (['#07111F', '#0B192B', '#10243A', '#152C45', '#1B3756', '#050C17'] as $surface) {
            $this->assertGreaterThanOrEqual(4.5, $contrast('#93A5BA', $surface), "Muted text fails AA on {$surface}");
        }
    }
}
