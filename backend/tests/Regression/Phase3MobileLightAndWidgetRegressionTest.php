<?php

declare(strict_types=1);

namespace Tests\Regression;

use App\Models\Event;
use App\Models\EventWidget;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Models\UserRole;
use App\Services\EventQr\EventQrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase3MobileLightAndWidgetRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function createPublishedEventWithHost(): array
    {
        $organizer = Organizer::create(['name' => 'Phase3 Org', 'slug' => 'phase3-org']);
        $event = Event::allTenants()->create([
            'organizer_id' => $organizer->id,
            'slug' => 'phase3-event',
            'title' => 'Phase 3 Night Market',
            'category' => 'Food',
            'city' => 'Miami',
            'state_code' => 'FL',
            'date_str' => now()->addMonth()->format('l, F j, Y'),
            'time_str' => '6:00 PM - 11:00 PM',
            'event_date_iso' => now()->addMonth()->toDateString(),
            'start_time' => '18:00',
            'currency' => 'USD',
            'venue_name' => 'Bayfront Lawn',
            'venue_address' => 'Miami, FL',
            'organizer_name' => 'Phase3 Org',
            'organizer_phone' => '+13055550199',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
            'visibility' => 'public',
            'is_ordering_open' => true,
            'ticket_tiers' => [
                ['id' => 'tier-ga', 'name' => 'General Admission', 'priceUSD' => 15, 'availableStock' => 25, 'maxPerCustomer' => 6],
            ],
        ]);

        $host = User::create([
            'name' => 'Phase3 Host',
            'email' => 'phase3-host@example.test',
            'password' => bcrypt('password'),
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
        UserRole::create(['user_id' => $host->id, 'role' => 'event_host', 'is_active' => true, 'assigned_at' => now()]);
        OrganizerUser::create(['organizer_id' => $organizer->id, 'user_id' => $host->id, 'role' => 'event_owner', 'is_active' => true]);

        return [$event, $host];
    }

    public function test_mobile_stylesheet_does_not_hide_app_header_globally(): void
    {
        $source = (string) file_get_contents(public_path('css/07-page-specific.css'));
        $bundle = (string) file_get_contents(public_path('css/bundle-app.min.css'));

        foreach (['07-page-specific.css' => $source, 'bundle-app.min.css' => $bundle] as $label => $css) {
            preg_match_all('/([^{};]{0,60})\.eb-app-header\s*\{\s*display\s*:\s*none/i', $css, $matches);
            foreach ($matches[1] as $prefix) {
                $this->assertStringContainsString('#event-detail-page)', $prefix, "Unscoped .eb-app-header hide rule found in {$label}");
            }
            $this->assertFalse(str_contains($css, '.discovery-bottom-nav'), "Legacy .discovery-bottom-nav found in {$label}");
        }
    }

    public function test_light_theme_tokens_override_dark_surfaces_and_define_neutral_badge(): void
    {
        $lightCss = (string) file_get_contents(public_path('css/01-tokens-light.css'));
        $surfacesCss = (string) file_get_contents(public_path('css/04-surfaces-cards.css'));

        $this->assertStringContainsString('.eb-badge-neutral', $surfacesCss);
        $this->assertStringContainsString('html[data-theme="light"] .eb-hero-cinematic', $lightCss);
        $this->assertStringContainsString('html[data-theme="light"] .eb-digital-pass', $lightCss);
        $this->assertStringContainsString('html[data-theme="light"] .eb-checkout-bar', $lightCss);
        $this->assertStringContainsString('html[data-theme="light"] .eb-event-card-tag-food', $lightCss);
    }

    public function test_discovery_and_home_bottom_navigation_render_cleanly(): void
    {
        [$event] = $this->createPublishedEventWithHost();

        $discoveryHtml = $this->get('/events')->assertOk()->assertSee($event->title)->getContent();
        $this->assertStringContainsString('eb-customer-bottom-nav', $discoveryHtml);
        $this->assertStringNotContainsString('discovery-bottom-nav', $discoveryHtml);

        $homeHtml = $this->get('/')->assertOk()->getContent();
        $navPos = strpos($homeHtml, '<nav class="eb-customer-bottom-nav');
        $this->assertNotFalse($navPos);
        $navEnd = strpos($homeHtml, '</nav>', $navPos);
        $this->assertNotFalse($navEnd);
        $navMarkup = substr($homeHtml, $navPos, $navEnd - $navPos);
        $this->assertSame(1, substr_count($navMarkup, 'aria-current="page"'));
    }

    public function test_event_promotional_qr_uses_white_qr_surface_token(): void
    {
        [$event] = $this->createPublishedEventWithHost();
        app(EventQrService::class)->ensureFor($event);

        $html = $this->get('/events/'.$event->id)->assertOk()->getContent();

        $qrPos = strpos($html, 'id="event-qr"');
        $this->assertNotFalse($qrPos);
        $qrSnippet = substr($html, $qrPos, 800);
        $this->assertStringContainsString('iu-background-var-color-qr-surface', $qrSnippet);
        $this->assertStringNotContainsString('iu-background-var-color-legacy-heading', $qrSnippet);
    }

    public function test_host_widget_page_uses_eventbite_design_system_and_saves_config(): void
    {
        [$event, $host] = $this->createPublishedEventWithHost();

        $html = $this->actingAs($host)
            ->get('/host/events/'.$event->id.'/widget')
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('eb-page-header', $html);
        $this->assertStringContainsString('eb-card', $html);
        $this->assertStringContainsString('eb-metric-card', $html);
        $this->assertDoesNotMatchRegularExpression(
            '/class="[^"]*\b(max-w-4xl|bg-white|rounded-xl|space-y-\d+|bg-indigo-600|text-gray-\d+)\b/',
            $html
        );

        $this->actingAs($host)
            ->post('/host/events/'.$event->id.'/widget', [
                'type' => 'ticket_button',
                'size' => 'large',
                'theme' => 'light',
                'accent' => '#3f6212',
                'show_price' => '1',
                'show_date' => '1',
                'show_venue' => '0',
                'is_active' => '1',
            ])
            ->assertRedirect();

        $widget = EventWidget::where('event_id', $event->id)->first();
        $this->assertNotNull($widget);
        $this->assertSame('ticket_button', $widget->type);
        $this->assertSame('large', $widget->config['size'] ?? null);
        $this->assertSame('light', $widget->config['theme'] ?? null);
        $this->assertFalse((bool) ($widget->config['show_venue'] ?? true));
    }
}
