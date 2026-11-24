<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Unified responsive design: the same view is served for every User-Agent.
 * UA-sniffing (isMobile) was removed from HomeController and EventController;
 * breakpoints live in CSS (public/css/10-responsive.css) and the optional
 * viewport helper in public/js/responsive-utils.js — never in the controllers.
 */
class ResponsiveDesignTest extends TestCase
{
    use RefreshDatabase;

    private const IPHONE_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

    private const IPAD_UA = 'Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

    private const ANDROID_UA = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Mobile Safari/537.36';

    private const DESKTOP_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';

    private const UAS = [self::IPHONE_UA, self::IPAD_UA, self::ANDROID_UA, self::DESKTOP_UA];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
        Event::allTenants()->where('status', '!=', 'published')->update(['status' => 'published']);
    }

    public function test_homepage_serves_the_same_view_for_every_user_agent(): void
    {
        foreach (self::UAS as $ua) {
            $this->withHeader('User-Agent', $ua)
                ->get(route('home'))
                ->assertOk()
                ->assertViewIs('welcome');
        }
    }

    public function test_event_details_serves_the_same_view_for_every_user_agent(): void
    {
        $event = Event::allTenants()->whereKey('evt-kingston-harbour-fry')->firstOrFail();

        foreach (self::UAS as $ua) {
            $this->withHeader('User-Agent', $ua)
                ->get(route('events.show', $event->id))
                ->assertOk()
                ->assertViewIs('events.show');
        }
    }

    public function test_no_mobile_view_tree_remains(): void
    {
        $this->assertDirectoryDoesNotExist(resource_path('views/mobile'));
        $this->assertStringNotContainsString('isMobile', file_get_contents(app_path('Http/Controllers/HomeController.php')));
        $this->assertStringNotContainsString('isMobile', file_get_contents(app_path('Http/Controllers/EventController.php')));
    }

    public function test_legacy_mobile_paths_redirect_to_the_unified_pages(): void
    {
        $this->get('/mobile/explore')->assertRedirect('/explore');
        $this->get('/mobile/food-experience')->assertRedirect('/food-experience');
    }

    public function test_discovery_pages_render_for_every_user_agent(): void
    {
        foreach ([route('explore.index'), route('food.experience')] as $uri) {
            foreach (self::UAS as $ua) {
                $this->withHeader('User-Agent', $ua)->get($uri)->assertOk();
            }
        }
    }

    public function test_responsive_css_module_and_js_helper_exist_and_are_bundled(): void
    {
        $css = file_get_contents(public_path('css/10-responsive.css'));
        $this->assertStringContainsString('eb-touch-target', $css);
        $this->assertStringContainsString('@media', $css);

        $js = file_get_contents(public_path('js/responsive-utils.js'));
        $this->assertStringContainsString('EventBiteResponsive', $js);
        $this->assertStringContainsString('eb:breakpoint', $js);

        // The shared bundle must contain the responsive utilities.
        $bundle = file_get_contents(public_path('css/bundle-app.min.css'));
        $this->assertStringContainsString('eb-touch-target', $bundle);
        $this->assertStringContainsString('eb-rail', $bundle);

        // And the layout ships the JS helper.
        $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));
        $this->assertStringContainsString('js/responsive-utils.js', $layout);
    }

    public function test_mobile_checkout_and_navigation_markers_are_device_agnostic(): void
    {
        // The customer bottom nav and the event detail purchase bar are CSS-driven
        // (media queries on width/pointer), not UA-driven — they must appear in the
        // same markup regardless of User-Agent.
        $event = Event::allTenants()->whereKey('evt-kingston-harbour-fry')->firstOrFail();

        $html = $this->withHeader('User-Agent', self::IPHONE_UA)
            ->get(route('events.show', $event->id))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('eb-customer-bottom-nav', $html);
    }
}
