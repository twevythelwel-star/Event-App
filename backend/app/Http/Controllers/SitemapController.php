<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Seo\EventBiteSitemap;
use Illuminate\Http\Response;

class SitemapController extends Controller
{
    public function __invoke(EventBiteSitemap $sitemap): Response
    {
        $content = $sitemap->index();

        return response($content, 200)
            ->header('Content-Type', 'application/xml; charset=UTF-8')
            ->header('Cache-Control', 'public, max-age=3600');
    }

    public function events(EventBiteSitemap $sitemap): Response
    {
        $content = $sitemap->events();

        return response($content, 200)
            ->header('Content-Type', 'application/xml; charset=UTF-8')
            ->header('Cache-Control', 'public, max-age=3600');
    }

    public function locations(EventBiteSitemap $sitemap): Response
    {
        $content = $sitemap->locations();

        return response($content, 200)
            ->header('Content-Type', 'application/xml; charset=UTF-8')
            ->header('Cache-Control', 'public, max-age=3600');
    }

    public function legal(EventBiteSitemap $sitemap): Response
    {
        $content = $sitemap->legal();

        return response($content, 200)
            ->header('Content-Type', 'application/xml; charset=UTF-8')
            ->header('Cache-Control', 'public, max-age=3600');
    }

    public function main(EventBiteSitemap $sitemap): Response
    {
        $content = $sitemap->main();

        return response($content, 200)
            ->header('Content-Type', 'application/xml; charset=UTF-8')
            ->header('Cache-Control', 'public, max-age=3600');
    }
}
