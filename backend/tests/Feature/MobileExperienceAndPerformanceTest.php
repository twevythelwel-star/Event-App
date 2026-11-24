<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Support\AssetVersion;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The unified responsive surfaces and the front-end performance fixes: no hot-linked stock photography
 * (the PhotoLibrary / visual-asset image system instead), no unused Livewire assets on every page, a
 * registered offline service worker, cache-busted (?v=) static assets served with proper cache headers,
 * and minified stylesheets. There is no longer a separate mobile view tree — one responsive markup
 * serves every viewport, so these tests exercise the same pages with mobile and desktop user agents.
 */
class MobileExperienceAndPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private const MOBILE_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

    private const DESKTOP_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';

    private function mobileGet(string $uri)
    {
        return $this->withHeader('User-Agent', self::MOBILE_UA)->get($uri);
    }

    public function test_explore_cards_use_the_photo_library_or_artwork_not_stock_urls(): void
    {
        $response = $this->get(route('explore.index'))->assertOk();
        $html = $response->getContent();

        $this->assertStringNotContainsString('unsplash', $html);
        $this->assertStringNotContainsString('images.unsplash.com', $html);
        // Eight category cards, each rendered through the responsive image component (a <picture> with an <img>).
        $this->assertSame(8, substr_count($html, 'class="category-card-image"'));
        $this->assertStringContainsString('<picture', $html);
        // Every card image resolves to a first-party URL: a library photo route or bundled artwork, never an
        // external hot-link (app.url is http://localhost under tests, allowed by the lookahead).
        $this->assertMatchesRegularExpression('#src="([^"]+)"#', $html);
        $this->assertDoesNotMatchRegularExpression('#src="https?://(?!localhost|127\.0\.0\.1)[^"]+"#', $html);
    }

    public function test_mobile_food_experience_has_no_hardcoded_stock_images(): void
    {
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
        Event::allTenants()->where('status', '!=', 'published')->update(['status' => 'published']);

        $html = $this->get(route('food.experience'))->assertOk()->getContent();

        $this->assertStringNotContainsString('unsplash', $html);
        $this->assertStringNotContainsString('food-hero.jpg', $html);
        $this->assertStringContainsString('food-grid', $html);
        $this->assertDoesNotMatchRegularExpression('#src="https?://(?!localhost|127\.0\.0\.1)[^"]+"#', $html);
    }

    public function test_event_details_uses_the_responsive_image_system_on_mobile_ua(): void
    {
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
        $event = Event::allTenants()->whereKey('evt-kingston-harbour-fry')->firstOrFail();
        $event->update(['status' => 'published']);

        // A mobile User-Agent now receives the same unified events.show view as desktop.
        $html = $this->mobileGet(route('events.show', $event->id))->assertOk()->getContent();

        $this->assertStringNotContainsString('unsplash', $html);
        $this->assertStringNotContainsString('mobile-event-container', $html);
        $this->assertStringContainsString('detail-hero', $html);
        $this->assertStringContainsString('<picture', $html);
    }

    public function test_homepage_is_the_unified_responsive_view_on_mobile_ua(): void
    {
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
        Event::allTenants()->where('status', '!=', 'published')->update(['status' => 'published']);

        // A mobile User-Agent now receives the same welcome view as desktop — no mobile.* view tree.
        $html = $this->mobileGet(route('home'))->assertOk()->getContent();

        $this->assertStringNotContainsString('unsplash', $html);
        $this->assertStringNotContainsString('hero-events.jpg', $html);
        $this->assertStringNotContainsString('mobile-home-container', $html);
        $this->assertStringContainsString('Featured events', $html);
        $this->assertStringContainsString('eb-event-card', $html);
    }

    public function test_layout_drops_livewire_assets_and_versions_static_files(): void
    {
        $html = $this->get(route('login'))->assertOk()->getContent();

        // Livewire components exist in the codebase but are never mounted, so its assets are not loaded.
        $this->assertStringNotContainsString('livewire', strtolower($html));
        $this->assertStringNotContainsString('@livewire', $html);

        // Stylesheets ship as one concatenated, minified, versioned bundle; scripts carry the same ?v=.
        $this->assertStringContainsString('css/bundle-app.min.css?v=', $html);
        $this->assertStringContainsString('js/animations.js?v=', $html);
        $this->assertStringContainsString('js/service-worker-registration.js?v=', $html);
        $this->assertStringContainsString('js/performance-optimizer.js?v=', $html);
        $this->assertStringContainsString('js/responsive-utils.js?v=', $html);
        $this->assertStringContainsString('defer', $html);
    }

    public function test_asset_versioning_appends_filemtime_and_skips_missing_files(): void
    {
        $versioned = AssetVersion::url('css/brand.min.css');
        $this->assertStringContainsString('css/brand.min.css?v='.filemtime(public_path('css/brand.min.css')), $versioned);

        $missing = AssetVersion::url('css/does-not-exist.css');
        $this->assertStringNotContainsString('?v=', $missing);
        $this->assertStringEndsWith('css/does-not-exist.css', $missing);
    }

    public function test_offline_service_worker_is_registered_and_manifest_is_a_valid_pwa(): void
    {
        $this->assertFileExists(public_path('offline-sw.js'));
        $this->assertFileExists(public_path('js/service-worker-registration.js'));
        $this->assertFileExists(public_path('js/performance-optimizer.js'));

        $registration = file_get_contents(public_path('js/service-worker-registration.js'));
        $this->assertStringContainsString("'/offline-sw.js'", $registration);
        $this->assertStringContainsString('serviceWorker', $registration);

        $manifest = json_decode(file_get_contents(public_path('site.webmanifest')), true);
        $this->assertIsArray($manifest);
        $this->assertSame('/', $manifest['id']);
        $this->assertSame('/', $manifest['scope']);
        $this->assertNotEmpty($manifest['icons']);
        $this->assertNotEmpty($manifest['shortcuts']);

        // Apache cache rules: immutable only for versioned (?v=) static assets.
        $htaccess = file_get_contents(public_path('.htaccess'));
        $this->assertStringContainsString('immutable', $htaccess);
        $this->assertStringContainsString('EB_STATIC_ASSET', $htaccess);
    }

    public function test_minified_stylesheets_exist_and_are_smaller_than_the_sources(): void
    {
        foreach (['01-tokens', '01-tokens-light', '02-typography-layout', '03-buttons-forms', '04-surfaces-cards',
            '05-navigation-motion', '06-components', '06-progressive-disclosure', '07-page-specific',
            '08-button-variants', '10-responsive', 'admin-console', 'theme-toggle',
            'animations', 'brand', 'ticket-collection'] as $name) {
            $source = public_path("css/{$name}.css");
            $minified = public_path("css/{$name}.min.css");
            $this->assertFileExists($minified, "Missing minified stylesheet {$name}.min.css — run npm run minify:css.");
            $this->assertLessThan(filesize($source), filesize($minified));
        }
    }

    public function test_desktop_event_page_is_unaffected(): void
    {
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
        $event = Event::allTenants()->whereKey('evt-kingston-harbour-fry')->firstOrFail();
        $event->update(['status' => 'published']);

        $this->withHeader('User-Agent', self::DESKTOP_UA)
            ->get(route('events.show', $event->id))
            ->assertOk()
            ->assertDontSee('mobile-event-container', false);
    }
}
