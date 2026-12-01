<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Discovery\HomeSections;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Premium-platform performance work: critical CSS inlined in the layout, the
 * design-system bundle and fonts deferred, the web-vitals monitor script and
 * its ingest endpoint, cache headers/compression in .htaccess, the homepage
 * query-result cache with write-through invalidation, and the public-listing
 * index migration.
 */
class PerformanceOptimizationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_critical_css_is_inlined_and_the_bundle_is_deferred(): void
    {
        $critical = file_get_contents(public_path('css/critical.css'));
        $this->assertNotFalse($critical);
        $this->assertStringContainsString('--color-background', $critical);
        $this->assertStringContainsString('.eb-app-shell', $critical);
        $this->assertStringContainsString('.eb-home-hero', $critical);
        // Small enough to inline on every page without inflating the document.
        $this->assertLessThan(20 * 1024, strlen($critical));

        $html = $this->get('/login')->assertOk()->getContent();

        // Critical CSS ships inline in <head>.
        $this->assertStringContainsString('<style>', $html);
        $this->assertStringContainsString('--color-surface-recessed', $html);

        // The full bundle is preloaded + applied non-render-blocking, with a
        // noscript fallback so no-JS clients still get the complete styles.
        $this->assertStringContainsString('rel="preload" as="style" href="', $html);
        $this->assertStringContainsString('css/bundle-app.min.css?v=', $html);
        $this->assertStringContainsString('media="print"', $html);
        $this->assertStringContainsString('<noscript><link rel="stylesheet"', $html);

        // csp-actions.js registers before the print-swap stylesheets and every external script carries the CSP nonce.
        $this->assertLessThan(strpos($html, 'data-csp-load="stylesheet.swap"'), strpos($html, 'js/csp-actions.js'));
        preg_match_all('/<script\b[^>]*\bsrc=/i', $html, $externalScripts);
        $this->assertNotEmpty($externalScripts[0]);
        foreach ($externalScripts[0] as $tag) {
            $this->assertMatchesRegularExpression('/\bnonce="[^"]+"/i', $tag, "External script tag missing CSP nonce: {$tag}");
        }

        $cspActions = file_get_contents(public_path('js/csp-actions.js'));
        $this->assertStringContainsString("querySelectorAll('link[data-csp-load]')", (string) $cspActions);
    }

    public function test_performance_monitor_script_and_config_are_wired(): void
    {
        $this->assertFileExists(public_path('js/performance-monitor.js'));
        $monitor = file_get_contents(public_path('js/performance-monitor.js'));
        $this->assertStringContainsString('largest-contentful-paint', $monitor);
        $this->assertStringContainsString('layout-shift', $monitor);
        $this->assertStringContainsString('sendBeacon', $monitor);

        $html = $this->get('/login')->assertOk()->getContent();
        $this->assertStringContainsString('js/performance-monitor.js?v=', $html);
        $this->assertStringContainsString('window.__eventBitePerf', $html);

        $config = config('performance');
        $this->assertSame(1500, $config['budgets']['fcp']);
        $this->assertSame(2500, $config['budgets']['lcp']);
        $this->assertSame(0.1, $config['budgets']['cls']);
        $this->assertSame(3500, $config['budgets']['tti']);
        $this->assertSame('/performance/vitals', $config['monitoring']['endpoint']);
    }

    public function test_vitals_endpoint_accepts_and_stores_a_report(): void
    {
        $response = $this->postJson('/performance/vitals', [
            'path' => '/',
            'metrics' => ['fcp' => 1200, 'lcp' => 2300, 'cls' => 0.05, 'ttfb' => 300],
            'exceeded' => [],
            'connection' => '4g',
        ]);
        $response->assertOk()->assertJson(['success' => true]);

        $samples = Cache::get('perf:vitals:samples', []);
        $this->assertCount(1, $samples);
        $this->assertSame('/', $samples[0]['path']);
        $this->assertSame(1200.0, $samples[0]['metrics']['fcp']);

        // Budget breaches are recorded on the sample and logged.
        $this->postJson('/performance/vitals', [
            'metrics' => ['lcp' => 9000],
            'exceeded' => ['lcp'],
        ])->assertOk();
        $samples = Cache::get('perf:vitals:samples');
        $this->assertSame(['lcp'], end($samples)['exceeded']);
    }

    public function test_vitals_endpoint_validates_payloads(): void
    {
        $this->postJson('/performance/vitals', [])->assertUnprocessable();
        $this->postJson('/performance/vitals', ['metrics' => ['not_a_metric' => 'abc']])
            ->assertUnprocessable();
    }

    public function test_htaccess_has_caching_compression_and_security_headers(): void
    {
        $htaccess = file_get_contents(public_path('.htaccess'));

        // Existing versioned/unversioned cache rules.
        $this->assertStringContainsString('immutable', $htaccess);
        $this->assertStringContainsString('EB_STATIC_ASSET', $htaccess);

        // New: compression, expiry fallback, hardening headers.
        $this->assertStringContainsString('mod_deflate', $htaccess);
        $this->assertStringContainsString('DEFLATE', $htaccess);
        $this->assertStringContainsString('mod_expires', $htaccess);
        $this->assertStringContainsString('X-Content-Type-Options', $htaccess);
        $this->assertStringContainsString('Referrer-Policy', $htaccess);
        $this->assertStringContainsString('Permissions-Policy', $htaccess);
    }

    public function test_homepage_sections_are_cached_and_flushed_on_event_writes(): void
    {
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);

        $first = HomeSections::upcoming();
        $this->assertNotEmpty($first);
        $this->assertTrue(Cache::has('perf:upcoming-events'));

        // Second call is served from cache (same collection instance contents).
        $this->assertEquals($first->pluck('id')->all(), HomeSections::upcoming()->pluck('id')->all());

        // A homepage payload is cached per market key.
        HomeSections::build(null);
        $this->assertTrue(Cache::has('perf:home-sections:all'));

        // Saving an event flushes the homepage caches.
        $event = $first->first();
        $event->touch();
        $this->assertFalse(Cache::has('perf:upcoming-events'));
        $this->assertFalse(Cache::has('perf:home-sections:all'));
    }

    public function test_public_pages_stay_within_query_budgets(): void
    {
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);

        $countQueries = function (string $path) {
            DB::flushQueryLog();
            DB::enableQueryLog();

            try {
                // Second request: homepage payloads are served from the section cache,
                // /events stock comes from the two grouped aggregate queries.
                $this->get($path)->assertOk();
            } finally {
                $count = count(DB::getQueryLog());
                DB::disableQueryLog();
            }

            return $count;
        };

        // Warm the caches first.
        $this->get('/')->assertOk();
        $this->get('/events')->assertOk();

        $this->assertLessThanOrEqual(40, $countQueries('/'));
        $this->assertLessThanOrEqual(60, $countQueries('/events'));
    }

    public function test_public_listing_index_migration_exists(): void
    {
        $file = database_path('migrations/2026_11_17_000078_add_public_listing_index_to_events.php');
        $this->assertFileExists($file);
        $source = file_get_contents($file);
        $this->assertStringContainsString('events_public_listing_idx', $source);
        $this->assertStringContainsString("'status', 'visibility', 'event_date_iso'", $source);
    }
}
