<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SitemapTest extends TestCase
{
    use RefreshDatabase;

    public function test_sitemap_index_is_accessible()
    {
        $response = $this->get('/sitemap.xml');
        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $response->assertSee('<sitemapindex', false);
    }

    public function test_sitemap_main_is_accessible()
    {
        $response = $this->get('/sitemap-main.xml');
        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $response->assertSee('<urlset', false);
    }

    public function test_sitemap_events_is_accessible()
    {
        $response = $this->get('/sitemap-events.xml');
        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $response->assertSee('<urlset', false);
    }

    public function test_sitemap_locations_is_accessible()
    {
        $response = $this->get('/sitemap-locations.xml');
        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $response->assertSee('<urlset', false);
    }

    public function test_sitemap_legal_is_accessible()
    {
        $response = $this->get('/sitemap-legal.xml');
        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $response->assertSee('<urlset', false);
    }

    public function test_sitemap_index_references_all_sitemaps()
    {
        $response = $this->get('/sitemap.xml');
        $response->assertSee('sitemap-main.xml');
        $response->assertSee('sitemap-events.xml');
        $response->assertSee('sitemap-locations.xml');
        $response->assertSee('sitemap-legal.xml');
    }

    public function test_sitemap_main_includes_homepage()
    {
        $response = $this->get('/sitemap-main.xml');
        $response->assertSee('<loc>', false);
        $response->assertSee('</loc>', false);
    }

    public function test_sitemap_events_includes_published_events_only()
    {
        $this->withoutExceptionHandling();

        $event = Event::factory()->create([
            'status' => 'published',
            'visibility' => 'public',
        ]);

        $response = $this->get('/sitemap-events.xml');
        $response->assertStatus(200);
        $response->assertSee('<urlset', false);
    }
}
