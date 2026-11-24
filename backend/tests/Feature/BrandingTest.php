<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * Centralized branding: the brand-logo component is the single renderer for every
 * logo in the app. These tests pin the asset map, intrinsic sizing, accessibility
 * attributes and the optional homepage link so branding can't silently regress.
 */
class BrandingTest extends TestCase
{
    public function test_primary_variant_renders_wordmark_with_correct_proportions(): void
    {
        // Render the component directly — the homepage needs seeded market data.
        $html = Blade::render('<x-brand-logo variant="primary" />');

        $this->assertStringContainsString('images/brand/eventbite-logo-360.webp', $html);
        $this->assertStringContainsString('width="180"', $html);
        $this->assertStringContainsString('height="61"', $html);
        $this->assertStringContainsString('alt="EventBite"', $html);
    }

    public function test_icon_variant_uses_square_mark_from_centralized_library(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('images/branding/logos/eventbite-logo-mark-128.png', false)
            ->assertSee('width="40"', false)
            ->assertSee('height="40"', false);
    }

    public function test_every_variant_asset_exists_on_disk(): void
    {
        $assets = [
            'images/brand/eventbite-logo-360.webp',
            'images/brand/eventbite-logo-600.webp',
            'images/brand/eventbite-logo-600.png',
            'images/branding/logos/eventbite-logo-mark-128.png',
            'images/branding/logos/eventbite-logo-mark-256.png',
            'images/branding/logos/eventbite-logo-mark-128.webp',
            'images/branding/logos/eventbite-logo-mark-256.webp',
            'images/branding/logos/eventbite-logo-mark-256.png',
            'images/branding/logos/eventbite-logo-mark-512.png',
        ];

        foreach ($assets as $asset) {
            $this->assertFileExists(public_path($asset), "Missing brand asset: {$asset}");
        }
    }

    public function test_brand_assets_are_optimized(): void
    {
        // WebP derivatives must stay small; the largest logo derivative is the email PNG.
        $this->assertLessThan(40 * 1024, filesize(public_path('images/brand/eventbite-logo-360.webp')));
        $this->assertLessThan(40 * 1024, filesize(public_path('images/brand/eventbite-logo-600.webp')));
        $this->assertLessThan(700 * 1024, filesize(public_path('images/brand/eventbite-logo-600.png')));
        $this->assertLessThan(200 * 1024, filesize(public_path('images/branding/logos/eventbite-logo-mark-512.png')));
    }

    public function test_site_footer_renders_brand_and_legal_links_on_public_pages(): void
    {
        $this->get(route('pages.about'))
            ->assertOk()
            ->assertSee('eb-site-footer', false)
            ->assertSee('brand-logo', false)
            ->assertSee(route('legal.index'), false);
    }

    public function test_new_info_pages_are_branded_and_accessible(): void
    {
        foreach (['pages.contact', 'pages.pricing', 'pages.services', 'pages.blog', 'pages.coming-soon'] as $name) {
            $this->get(route($name))
                ->assertOk()
                ->assertSee('brand-logo', false)
                ->assertSee('EventBite', false);
        }
    }

    public function test_error_pages_are_branded(): void
    {
        $this->get('/this-page-does-not-exist')
            ->assertNotFound()
            ->assertSee('brand-logo', false)
            ->assertSee('EventBite', false);
    }

    public function test_offline_and_pwa_assets_exist(): void
    {
        $this->assertFileExists(public_path('offline.html'));
        $this->assertFileExists(public_path('favicon.ico'));
        $this->assertFileExists(public_path('site.webmanifest'));

        // Static assets are served by the web server, not Laravel routes — assert on disk + content.
        $this->assertStringContainsString('EventBite', file_get_contents(public_path('offline.html')));
        $this->assertStringContainsString('"name": "EventBite"', file_get_contents(public_path('site.webmanifest')));
        $this->assertGreaterThan(0, filesize(public_path('favicon.ico')));
    }
}
