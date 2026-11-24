<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Models\Event;
use App\Models\TargetMarket;
use App\Support\LegalPages;
use Carbon\Carbon;

class EventBiteSitemap
{
    public function main(): string
    {
        $urls = [
            [
                'loc' => route('home'),
                'lastmod' => Carbon::now()->toAtomString(),
                'changefreq' => 'daily',
                'priority' => '1.0',
            ],
        ];

        return $this->generateSitemap($urls);
    }

    public function events(): string
    {
        $urls = [];

        Event::query()
            ->where('status', 'published')
            ->where('visibility', 'public')
            ->where(fn ($q) => $q->whereNull('event_date_iso')
                ->orWhereDate('event_date_iso', '>=', now()->toDateString()))
            ->orderBy('event_date_iso')
            ->chunk(1000, function ($events) use (&$urls) {
                foreach ($events as $event) {
                    $coverImage = $event->coverImage();
                    $urls[] = [
                        'loc' => route('events.show', $event->id),
                        'lastmod' => $event->updated_at->toAtomString(),
                        'changefreq' => 'weekly',
                        'priority' => '0.8',
                        'image' => $coverImage ? [
                            'loc' => $coverImage->src,
                            'title' => $event->title,
                            'caption' => $event->description,
                        ] : null,
                    ];
                }
            });

        return $this->generateSitemap($urls);
    }

    public function locations(): string
    {
        $urls = [];

        TargetMarket::where('is_enabled', true)
            ->orderBy('state_code')
            ->orderBy('city')
            ->get()
            ->each(function ($location) use (&$urls) {
                $urls[] = [
                    'loc' => route('locations.catalog', ['market' => $location->id]),
                    'lastmod' => $location->updated_at->toAtomString(),
                    'changefreq' => 'monthly',
                    'priority' => '0.6',
                ];
            });

        return $this->generateSitemap($urls);
    }

    public function legal(): string
    {
        $urls = [];
        $pages = LegalPages::PAGES;

        foreach ($pages as $slug => $page) {
            $urls[] = [
                'loc' => route('legal.show', $slug),
                'lastmod' => Carbon::now()->toAtomString(),
                'changefreq' => 'monthly',
                'priority' => '0.3',
            ];
        }

        return $this->generateSitemap($urls);
    }

    public function index(): string
    {
        $urls = [
            ['loc' => route('sitemap.main')],
            ['loc' => route('sitemap.events')],
            ['loc' => route('sitemap.locations')],
            ['loc' => route('sitemap.legal')],
        ];

        return $this->generateSitemapIndex($urls);
    }

    private function generateSitemap(array $urls): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'.PHP_EOL;
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';
        $xml .= ' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"';
        $xml .= ' xmlns:video="http://www.google.com/schemas/sitemap-video/1.1"';
        $xml .= ' xmlns:news="http://www.google.com/schemas/sitemap-news/0.9"';
        $xml .= ' xmlns:xhtml="http://www.w3.org/1999/xhtml">'.PHP_EOL;

        foreach ($urls as $url) {
            $xml .= '  <url>'.PHP_EOL;
            $xml .= '    <loc>'.htmlspecialchars($url['loc'], ENT_XML1).'</loc>'.PHP_EOL;

            if (! empty($url['lastmod'])) {
                $xml .= '    <lastmod>'.$url['lastmod'].'</lastmod>'.PHP_EOL;
            }

            if (! empty($url['changefreq'])) {
                $xml .= '    <changefreq>'.$url['changefreq'].'</changefreq>'.PHP_EOL;
            }

            if (! empty($url['priority'])) {
                $xml .= '    <priority>'.$url['priority'].'</priority>'.PHP_EOL;
            }

            if (! empty($url['image'])) {
                $xml .= '    <image:image>'.PHP_EOL;
                $xml .= '      <image:loc>'.htmlspecialchars($url['image']['loc'], ENT_XML1).'</image:loc>'.PHP_EOL;
                if (! empty($url['image']['title'])) {
                    $xml .= '      <image:title>'.htmlspecialchars($url['image']['title'], ENT_XML1).'</image:title>'.PHP_EOL;
                }
                if (! empty($url['image']['caption'])) {
                    $xml .= '      <image:caption>'.htmlspecialchars($url['image']['caption'], ENT_XML1).'</image:caption>'.PHP_EOL;
                }
                $xml .= '    </image:image>'.PHP_EOL;
            }

            $xml .= '  </url>'.PHP_EOL;
        }

        $xml .= '</urlset>';

        return $xml;
    }

    private function generateSitemapIndex(array $sitemaps): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'.PHP_EOL;
        $xml .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'.PHP_EOL;

        foreach ($sitemaps as $sitemap) {
            $xml .= '  <sitemap>'.PHP_EOL;
            $xml .= '    <loc>'.htmlspecialchars($sitemap['loc'], ENT_XML1).'</loc>'.PHP_EOL;
            $xml .= '    <lastmod>'.Carbon::now()->toAtomString().'</lastmod>'.PHP_EOL;
            $xml .= '  </sitemap>'.PHP_EOL;
        }

        $xml .= '</sitemapindex>';

        return $xml;
    }
}
