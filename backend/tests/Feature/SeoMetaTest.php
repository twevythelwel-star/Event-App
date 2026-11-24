<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * SEO contract: exactly one meta description per page (the layout used to emit the
 * homepage description AND each view pushed its own — duplicates), per-page
 * descriptions actually reaching the tag, and private surfaces emitting noindex.
 */
class SeoMetaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
    }

    private function metaContent(string $html, string $name): array
    {
        preg_match_all('/<meta\s+name="'.$name.'"\s+content="([^"]*)"/i', $html, $m);

        return $m[1];
    }

    public function test_public_pages_emit_exactly_one_page_specific_description(): void
    {
        $cases = [
            '/' => 'Discover and book tickets',
            '/events' => 'Browse upcoming events',
            '/about' => 'platform for discovering events',
            '/contact' => 'attendee support',
        ];

        foreach ($cases as $url => $expectedFragment) {
            $html = $this->get($url)->assertOk()->getContent();
            $descriptions = $this->metaContent($html, 'description');
            $this->assertCount(1, $descriptions, "{$url} must emit exactly one meta description");
            $this->assertStringContainsString($expectedFragment, $descriptions[0], "{$url} description");
        }
    }

    public function test_event_page_uses_the_event_description_not_the_homepage_one(): void
    {
        $event = Event::where('status', 'published')->firstOrFail();
        $html = $this->get('/events/'.$event->id)->assertOk()->getContent();

        $descriptions = $this->metaContent($html, 'description');
        $this->assertCount(1, $descriptions);
        $this->assertStringNotContainsString('Discover and book tickets for live music', $descriptions[0]);
        // The same description feeds Open Graph and Twitter cards.
        preg_match('/property="og:description" content="([^"]*)"/', $html, $og);
        $this->assertSame($descriptions[0], $og[1] ?? '');
    }

    public function test_public_pages_are_indexable(): void
    {
        foreach (['/', '/events', '/about', '/legal'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $robots = $this->metaContent($html, 'robots');
            $this->assertSame(['index, follow'], $robots, "{$url} should be indexable");
        }
    }

    public function test_auth_and_private_surfaces_are_noindex(): void
    {
        // Guest-reachable but private flows.
        foreach (['/login', '/register', '/forgot-password'] as $url) {
            $robots = $this->metaContent($this->get($url)->assertOk()->getContent(), 'robots');
            $this->assertStringContainsString('noindex', $robots[0] ?? '', "{$url} should be noindex");
        }

        // Authenticated account areas.
        $host = $this->user('host@islandevents.example');
        foreach (['/host/dashboard', '/settings', '/my-tickets', '/saved', '/wallet'] as $url) {
            $robots = $this->metaContent($this->actingAs($host)->get($url)->assertOk()->getContent(), 'robots');
            $this->assertStringContainsString('noindex', $robots[0] ?? '', "{$url} should be noindex");
        }
    }

    public function test_checkout_and_studio_paths_are_noindex(): void
    {
        $event = Event::where('status', 'published')->firstOrFail();
        $host = $this->user('host@islandevents.example');

        foreach ([
            '/events/'.$event->id.'/order/guest',
            '/events/'.$event->id.'/edit',
            '/events/'.$event->id.'/ticketing',
        ] as $url) {
            $html = $this->actingAs($host)->get($url);
            if ($html->status() === 200) {
                $robots = $this->metaContent($html->getContent(), 'robots');
                $this->assertStringContainsString('noindex', $robots[0] ?? '', "{$url} should be noindex");
            }
        }
    }

    public function test_robots_txt_sitemap_points_at_this_deployment(): void
    {
        $response = $this->get('/robots.txt')->assertOk();
        $this->assertStringContainsString('Sitemap: '.route('sitemap.index'), $response->getContent());
        $this->assertStringNotContainsString('eventbite.com', $response->getContent());
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }
}
