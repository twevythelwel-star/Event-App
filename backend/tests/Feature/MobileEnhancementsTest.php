<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Mobile polish deliverables: the enhancements stylesheet is bundled, the enhancements script is
 * loaded by the app layout, the celebration component renders accessibly, and the engagement
 * analytics beacon accepts only whitelisted events.
 */
class MobileEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_mobile_css_module_is_bundled_for_app_and_admin(): void
    {
        $this->assertFileExists(public_path('css/11-mobile-enhancements.css'));
        $this->assertFileExists(public_path('css/11-mobile-enhancements.min.css'));

        $app = file_get_contents(public_path('css/bundle-app.min.css'));
        $admin = file_get_contents(public_path('css/bundle-admin.min.css'));
        $this->assertStringContainsString('eb-mobile-cta', $app);
        $this->assertStringContainsString('eb-mobile-cta', $admin);
    }

    public function test_mobile_js_is_loaded_by_the_app_layout(): void
    {
        $this->assertFileExists(public_path('js/mobile-enhancements.js'));

        $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));
        $this->assertStringContainsString('js/mobile-enhancements.js', $layout);

        $script = file_get_contents(public_path('js/mobile-enhancements.js'));
        $this->assertStringContainsString('/mobile/engagement', $script);
        $this->assertStringContainsString('IntersectionObserver', $script);
        $this->assertStringContainsString('navigator.vibrate', $script);
        // Analytics can always be switched off per page.
        $this->assertStringContainsString('nomobile', $script);
    }

    public function test_celebration_component_renders_an_accessible_status(): void
    {
        $html = view('components.celebration', ['show' => true, 'title' => 'Test title'])->render();

        $this->assertStringContainsString('role="status"', $html);
        $this->assertStringContainsString('Test title', $html);
        $this->assertStringContainsString('aria-hidden="true"', $html);

        $this->assertSame('', trim(view('components.celebration', ['show' => false])->render()));
    }

    public function test_engagement_beacon_accepts_whitelisted_events_and_counts_them(): void
    {
        $this->postJson(route('mobile.engagement'), [
            'event' => 'calendar_add',
            'path' => '/events/some-event',
            'device' => 'phone',
        ])->assertAccepted()->assertJson(['ok' => true]);

        $this->postJson(route('mobile.engagement'), [
            'event' => 'calendar_add',
            'path' => '/events/some-event',
            'device' => 'phone',
        ])->assertAccepted();

        $counts = Cache::get('mobile_analytics:'.now()->toDateString());
        $this->assertSame(2, $counts['calendar_add']);
        $this->assertSame(2, $counts['paths']['/events/some-event']);
        $this->assertSame(2, $counts['devices']['phone']);
    }

    public function test_engagement_beacon_rejects_unknown_events(): void
    {
        $this->postJson(route('mobile.engagement'), ['event' => 'not_a_real_event'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('event');
    }

    public function test_checkout_ticket_page_shows_celebration_for_settled_orders(): void
    {
        // Structural check: the celebration is wired into the ticket pass page.
        $view = file_get_contents(resource_path('views/checkout/ticket.blade.php'));
        $this->assertStringContainsString('x-celebration', $view);
    }
}
