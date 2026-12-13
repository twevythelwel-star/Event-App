<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every page names exactly one canonical URL: the one the page pushes, or else its own URL. Regression: the layout
 * printed the default after any pushed canonical, so public pages named two different canonical URLs.
 */
class CanonicalLinkTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> */
    private function canonicalUrls(string $html): array
    {
        preg_match_all('/<link rel="canonical" href="([^"]*)">/', $html, $matches);

        return $matches[1];
    }

    public function test_a_page_that_pushes_a_canonical_url_names_only_that_one(): void
    {
        $html = $this->get(route('pages.about'))->assertOk()->getContent();

        $this->assertSame([route('pages.about')], $this->canonicalUrls((string) $html));
    }

    public function test_the_home_page_names_only_the_application_url(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertSame([config('app.url')], $this->canonicalUrls((string) $html));
    }

    public function test_a_page_without_its_own_canonical_url_names_its_current_url(): void
    {
        $html = $this->get(route('login'))->assertOk()->getContent();

        $this->assertSame([route('login')], $this->canonicalUrls((string) $html));
    }
}
