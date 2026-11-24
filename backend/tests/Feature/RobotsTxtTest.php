<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

class RobotsTxtTest extends TestCase
{
    public function test_robots_txt_is_accessible()
    {
        $response = $this->get('/robots.txt');
        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
    }

    public function test_robots_txt_blocks_admin_routes()
    {
        $response = $this->get('/robots.txt');
        $response->assertSee('Disallow: /admin');
    }

    public function test_robots_txt_blocks_auth_routes()
    {
        $response = $this->get('/robots.txt');
        $response->assertSee('Disallow: /login');
        $response->assertSee('Disallow: /register');
    }

    public function test_robots_txt_blocks_api_routes()
    {
        $response = $this->get('/robots.txt');
        $response->assertSee('Disallow: /api');
    }

    public function test_robots_txt_blocks_mobile_routes()
    {
        $response = $this->get('/robots.txt');
        $response->assertSee('Disallow: /mobile');
    }

    public function test_robots_txt_includes_sitemap_reference()
    {
        $response = $this->get('/robots.txt');
        $response->assertSee('Sitemap:');
    }

    public function test_robots_txt_allows_public_routes()
    {
        $response = $this->get('/robots.txt');
        $response->assertSee('Allow: /');
    }
}
