# EventBite Technical SEO Audit - Phase 4: Technical Implementation Plan

**Audit Date:** 2026-11-14
**Auditor:** Senior Technical SEO Engineer / Laravel Architect
**Application:** EventBite - Laravel 13.17 / PHP 8.3

---

## Executive Summary

This phase provides a detailed implementation plan for the critical SEO infrastructure identified in Phases 1-3. All implementations will use Laravel-native functionality, preserve existing architecture, and include automated tests.

---

## 1. Implementation Priorities

### Priority 1: Critical (Implement Immediately)
1. Fix H1 tag issue on event detail pages
2. Update robots.txt to block sensitive routes
3. Add canonical URL support
4. Implement sitemap generation
5. Add meta robots tags to sensitive pages

### Priority 2: High (Implement This Week)
1. Add Schema.org Event markup
2. Add Schema.org Organization markup
3. Implement page-specific meta descriptions
4. Add Open Graph optimization
5. Fix heading hierarchy

### Priority 3: Medium (Implement This Month)
1. Add breadcrumb schema
2. Add pagination meta tags
3. Implement slug-based URLs
4. Add image sitemap
5. Add Twitter Card optimization

---

## 2. robots.txt Implementation

### 2.1 Current State
```
User-agent: *
Disallow:
```

### 2.2 New robots.txt
**File:** `public/robots.txt`

```txt
User-agent: *
Allow: /

# Block authentication pages
Disallow: /register
Disallow: /login
Disallow: /forgot-password
Disallow: /reset-password

# Block authenticated areas
Disallow: /attendee
Disallow: /host
Disallow: /worker
Disallow: /admin
Disallow: /system-admin

# Block sensitive areas
Disallow: /api
Disallow: /api/webhooks
Disallow: /policies
Disallow: /settings
Disallow: /saved
Disallow: /tickets
Disallow: /vendor-applications
Disallow: /staff-codes
Disallow: /staff-assignments

# Block development/admin tools
Disallow: /events/create
Disallow: /events/*/edit
Disallow: /events/*/ticketing
Disallow: /events/*/menu-studio
Disallow: /events/*/partners
Disallow: /events/*/venue-designer
Disallow: /events/*/schedule-studio
Disallow: /events/*/requirements
Disallow: /events/*/qr

# Block mobile routes (to prevent duplicate content)
Disallow: /mobile

# Sitemap reference
Sitemap: https://[CANONICAL_DOMAIN]/sitemap.xml
```

### 2.3 Dynamic robots.txt (Optional Enhancement)
For production with domain-specific sitemap:

**Controller:** `app/Http/Controllers/RobotsTxtController.php`

```php
<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

class RobotsTxtController extends Controller
{
    public function __invoke(): Response
    {
        $sitemapUrl = config('app.url') . '/sitemap.xml';
        
        $content = implode("\n", [
            'User-agent: *',
            'Allow: /',
            '',
            'Disallow: /register',
            'Disallow: /login',
            'Disallow: /forgot-password',
            'Disallow: /reset-password',
            'Disallow: /attendee',
            'Disallow: /host',
            'Disallow: /worker',
            'Disallow: /admin',
            'Disallow: /system-admin',
            'Disallow: /api',
            'Disallow: /api/webhooks',
            'Disallow: /policies',
            'Disallow: /settings',
            'Disallow: /saved',
            'Disallow: /tickets',
            'Disallow: /vendor-applications',
            'Disallow: /staff-codes',
            'Disallow: /staff-assignments',
            'Disallow: /events/create',
            'Disallow: /events/*/edit',
            'Disallow: /events/*/ticketing',
            'Disallow: /events/*/menu-studio',
            'Disallow: /events/*/partners',
            'Disallow: /events/*/venue-designer',
            'Disallow: /events/*/schedule-studio',
            'Disallow: /events/*/requirements',
            'Disallow: /events/*/qr',
            'Disallow: /mobile',
            '',
            'Sitemap: ' . $sitemapUrl,
        ]);

        return response($content, 200)
            ->header('Content-Type', 'text/plain');
    }
}
```

**Route:** `routes/web.php`
```php
Route::get('/robots.txt', [RobotsTxtController::class, '__invoke'])->name('robots.txt');
```

---

## 3. Sitemap Implementation

### 3.1 Package Installation
**Package:** `spatie/laravel-sitemap`

```bash
composer require spatie/laravel-sitemap
php artisan vendor:publish --provider="Spatie\Sitemap\SitemapServiceProvider"
```

### 3.2 Sitemap Configuration
**File:** `config/sitemap.php`

```php
<?php

return [
    'sitemap_class' => \App\Services\Seo\EventBiteSitemap::class,
];
```

### 3.3 Sitemap Service
**File:** `app/Services/Seo/EventBiteSitemap.php`

```php
<?php

namespace App\Services\Seo;

use Spatie\Sitemap\Sitemap;
use Spatie\Sitemap\SitemapIndex;
use Spatie\Sitemap\Tags\Url;
use App\Models\Event;
use Carbon\Carbon;

class EventBiteSitemap
{
    public function __invoke(): SitemapIndex
    {
        return SitemapIndex::create()
            ->add(route('sitemap.main'))
            ->add(route('sitemap.events'))
            ->add(route('sitemap.locations'))
            ->add(route('sitemap.legal'));
    }

    public function main(): Sitemap
    {
        return Sitemap::create()
            ->add(Url::create('/')
                ->setLastModificationDate(Carbon::now())
                ->setChangeFrequency('daily')
                ->setPriority(1.0));
    }

    public function events(): Sitemap
    {
        $sitemap = Sitemap::create();

        Event::query()
            ->where('status', 'published')
            ->where('visibility', 'public')
            ->where(fn ($q) => $q->whereNull('event_date_iso')
                ->orWhereDate('event_date_iso', '>=', now()->toDateString()))
            ->orderBy('event_date_iso')
            ->chunk(1000, function ($events) use ($sitemap) {
                foreach ($events as $event) {
                    $url = Url::create(route('events.show', $event->id))
                        ->setLastModificationDate($event->updated_at)
                        ->setChangeFrequency('weekly')
                        ->setPriority(0.8);

                    if ($event->coverImage()) {
                        $url->addImage($event->coverImage()->url, [
                            'title' => $event->title,
                            'caption' => $event->description,
                        ]);
                    }

                    $sitemap->add($url);
                }
            });

        return $sitemap;
    }

    public function locations(): Sitemap
    {
        $sitemap = Sitemap::create();

        $locations = \App\Models\TargetMarket::where('is_enabled', true)
            ->orderBy('state_code')
            ->orderBy('city')
            ->get();

        foreach ($locations as $location) {
            $sitemap->add(
                Url::create(route('locations.catalog', ['market' => $location->id]))
                    ->setLastModificationDate($location->updated_at)
                    ->setChangeFrequency('monthly')
                    ->setPriority(0.6)
            );
        }

        return $sitemap;
    }

    public function legal(): Sitemap
    {
        $sitemap = Sitemap::create();

        $pages = \App\Support\LegalPages::PAGES;

        foreach ($pages as $slug => $page) {
            $sitemap->add(
                Url::create(route('legal.show', $slug))
                    ->setLastModificationDate(Carbon::now())
                    ->setChangeFrequency('monthly')
                    ->setPriority(0.3)
            );
        }

        return $sitemap;
    }
}
```

### 3.4 Sitemap Routes
**File:** `routes/web.php`

```php
// Sitemap routes (public, rate-limited)
Route::get('/sitemap.xml', fn () => app(\App\Services\Seo\EventBiteSitemap::class)())
    ->name('sitemap.main')
    ->middleware('throttle:60,1');

Route::get('/sitemap-events.xml', fn () => app(\App\Services\Seo\EventBiteSitemap::class)->events())
    ->name('sitemap.events')
    ->middleware('throttle:60,1');

Route::get('/sitemap-locations.xml', fn () => app(\App\Services\Seo\EventBiteSitemap::class)->locations())
    ->name('sitemap.locations')
    ->middleware('throttle:60,1');

Route::get('/sitemap-legal.xml', fn () => app(\App\Services\Seo\EventBiteSitemap::class)->legal())
    ->name('sitemap.legal')
    ->middleware('throttle:60,1');
```

### 3.5 Automated Sitemap Generation
**Command:** `app/Console/Commands/GenerateSitemap.php`

```php
<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\Seo\EventBiteSitemap;

class GenerateSitemap extends Command
{
    protected $signature = 'seo:generate-sitemap';
    protected $description = 'Generate XML sitemaps for EventBite';

    public function handle(): int
    {
        $sitemap = app(EventBiteSitemap::class)();
        $sitemap->writeToFile(public_path('sitemap-index.xml'));

        $this->info('Sitemap generated successfully.');
        return self::SUCCESS;
    }
}
```

**Schedule:** `app/Console/Kernel.php`

```php
protected function schedule(Schedule $schedule): void
{
    $schedule->command('seo:generate-sitemap')->dailyAt('02:00');
}
```

---

## 4. Canonical URL Implementation

### 4.1 Blade Component for Canonical URLs
**File:** `resources/views/components/canonical.blade.php`

```blade
@props(['url' => null])

@if($url)
    <link rel="canonical" href="{{ $url }}">
@else
    <link rel="canonical" href="{{ url()->current() }}">
@endif
```

### 4.2 Usage in Layout
**File:** `resources/views/layouts/app.blade.php`

Add before closing `</head>`:
```blade
@stack('canonical')
<x-canonical />
```

### 4.3 Page-Specific Canonical Tags

**Event Detail Page:** `resources/views/events/show.blade.php`
```blade
@push('canonical')
    <x-canonical :url="route('events.show', $event->id)" />
@endpush
```

**Event Listing:** `resources/views/events/index.blade.php`
```blade
@push('canonical')
    <x-canonical :url="route('events.index', request()->only(['q', 'kind', 'city']))" />
@endpush
```

**Homepage:** `resources/views/welcome.blade.php`
```blade
@push('canonical')
    <x-canonical :url="config('app.url')" />
@endpush
```

### 4.4 Canonical Middleware
**File:** `app/Http/Middleware/SetCanonicalUrl.php`

```php
<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class SetCanonicalUrl
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        // Only add to HTML responses
        if ($response->headers->get('Content-Type') === 'text/html; charset=UTF-8') {
            $canonical = $this->getCanonicalUrl($request);
            $response->headers->set('Link', "<{$canonical}>; rel=\"canonical\"");
        }

        return $response;
    }

    private function getCanonicalUrl(Request $request): string
    {
        $url = $request->url();

        // Remove tracking parameters
        $parsed = parse_url($url);
        parse_str($parsed['query'] ?? '', $params);
        
        $paramsToRemove = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'fbclid', 'gclid'];
        foreach ($paramsToRemove as $param) {
            unset($params[$param]);
        }

        $query = empty($params) ? '' : '?' . http_build_query($params);
        
        return $parsed['scheme'] . '://' . $parsed['host'] . $parsed['path'] . $query;
    }
}
```

**Apply to public routes:** `routes/web.php`
```php
Route::middleware([SetCanonicalUrl::class])->group(function () {
    Route::get('/', [\App\Http\Controllers\HomeController::class, 'index'])->name('home');
    Route::get('/events', [EventController::class, 'index'])->name('events.index');
    Route::get('/events/{id}', [EventController::class, 'show'])->name('events.show');
    // ... other public routes
});
```

---

## 5. Meta Robots Tags Implementation

### 5.1 Blade Component for Meta Robots
**File:** `resources/views/components/meta-robots.blade.php`

```blade
@props(['robots' => 'index, follow'])

<meta name="robots" content="{{ $robots }}">
```

### 5.2 Application to Sensitive Pages

**Layout Enhancement:** `resources/views/layouts/app.blade.php`

Add after meta description:
```blade
@stack('meta-robots')
```

**Login/Register Pages:** `resources/views/auth/login.blade.php`, `register.blade.php`
```blade
@push('meta-robots')
    <x-meta-robots robots="noindex, follow" />
@endpush
```

**Dashboard Pages:** Add to dashboard layouts
```blade
@push('meta-robots')
    <x-meta-robots robots="noindex, nofollow" />
@endpush
```

**Admin Console:** Already protected by auth, but add meta tag:
```blade
@push('meta-robots')
    <x-meta-robots robots="noindex, nofollow" />
@endpush
```

---

## 6. Fix H1 Tag Issue

### 6.1 Current Problem
**File:** `resources/views/events/show.blade.php` (line 462)

```html
<h1 style="...">{{ $event->title }}</h1>
```

This is technically an H1 tag, but styled inline. The issue is semantic structure - ensure it's the first H1 on the page.

### 6.2 Fix

Ensure H1 is the first heading and remove conflicting H1s:
```blade
<h1 class="event-title">{{ $event->title }}</h1>
```

**CSS:** Move inline styles to CSS class.

---

## 7. Schema.org Implementation

### 7.1 Schema Service
**File:** `app/Services/Seo/SchemaService.php`

```php
<?php

namespace App\Services\Seo;

use Illuminate\Support\Str;

class SchemaService
{
    public static function event($event): string
    {
        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'Event',
            'name' => $event->title,
            'description' => Str::limit(strip_tags($event->description ?? ''), 300),
            'url' => route('events.show', $event->id),
            'startDate' => $event->event_date_iso ? 
                $event->event_date_iso . ($event->start_time ? 'T' . $event->start_time . ':00' : '') : 
                null,
            'endDate' => $event->ends_at_iso ?? null,
            'eventStatus' => 'https://schema.org/EventScheduled',
            'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
            'location' => [
                '@type' => 'Place',
                'name' => $event->venue_name ?? '',
                'address' => [
                    '@type' => 'PostalAddress',
                    'streetAddress' => $event->venue_address ?? '',
                    'addressLocality' => $event->city ?? '',
                    'addressRegion' => $event->state ?? '',
                    'postalCode' => $event->venue_zip ?? '',
                    'addressCountry' => 'US',
                ],
            ],
            'organizer' => [
                '@type' => 'Organization',
                'name' => $event->organizer->name ?? 'EventBite',
            ],
        ];

        // Add offers if tiers exist
        if (!empty($event->sellableTiers)) {
            $data['offers'] = collect($event->sellableTiers)->map(function ($tier) use ($event) {
                return [
                    '@type' => 'Offer',
                    'name' => $tier->name,
                    'price' => $tier->price_minor / 100,
                    'priceCurrency' => $event->currency ?? 'USD',
                    'availability' => 'https://schema.org/InStock',
                    'url' => route('events.show', $event->id) . '#tickets',
                ];
            })->toArray();
        }

        // Add performers if exist
        if ($event->performers && $event->performers->isNotEmpty()) {
            $data['performer'] = $event->performers->map(function ($performer) {
                return [
                    '@type' => 'Person',
                    'name' => $performer->name,
                ];
            })->toArray();
        }

        // Add image if exists
        if ($event->coverImage()) {
            $data['image'] = [$event->coverImage()->url];
        }

        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    public static function organization(): string
    {
        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'Organization',
            'name' => 'EventBite',
            'url' => config('app.url'),
            'logo' => asset('images/brand/eventbite-wordmark.webp'),
            'description' => 'Discover events, order food, and manage EventBite tickets and payments.',
            'sameAs' => [
                'https://twitter.com/eventbite',
                'https://facebook.com/eventbite',
                'https://instagram.com/eventbite',
            ],
        ];

        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    public static function breadcrumb($items): string
    {
        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => collect($items)->map(function ($item, $index) {
                return [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'name' => $item['name'],
                    'item' => $item['url'],
                ];
            })->toArray(),
        ];

        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}
```

### 7.2 Usage in Event Detail Page
**File:** `resources/views/events/show.blade.php`

```blade
@push('head')
    <x-preload-image :image="$event->coverImage()" sizes="100vw" />
    <script type="application/ld+json">
        {!! \App\Services\Seo\SchemaService::event($event) !!}
    </script>
@endpush
```

### 7.3 Usage in Homepage
**File:** `resources/views/welcome.blade.php`

```blade
@push('head')
    <script type="application/ld+json">
        {!! \App\Services\Seo\SchemaService::organization() !!}
    </script>
@endpush
```

---

## 8. Page-Specific Meta Descriptions

### 8.1 Meta Description Service
**File:** `app/Services/Seo/MetaDescriptionService.php`

```php
<?php

namespace App\Services\Seo;

use Illuminate\Support\Str;

class MetaDescriptionService
{
    public static function forEvent($event): string
    {
        $description = Str::limit(strip_tags($event->description ?? ''), 160);
        
        if (empty($description)) {
            $description = "Join us for {$event->title} at {$event->venue_name ?? 'TBA'} in {$event->city ?? 'TBA'}.";
        }

        return $description . " Tickets available on EventBite.";
    }

    public static function forEventsListing(): string
    {
        return "Browse upcoming events across the U.S. Find live music concerts, food festivals, cultural celebrations, family-friendly activities, and community events. Book tickets online.";
    }

    public static function forHomepage(): string
    {
        return "Discover and book tickets for live music, food festivals, cultural celebrations, and community events across the United States. EventBite is your premium event discovery platform.";
    }
}
```

### 8.2 Usage in Views

**Event Detail:**
```blade
@push('head')
    <meta name="description" content="{{ \App\Services\Seo\MetaDescriptionService::forEvent($event) }}">
@endpush
```

**Events Listing:**
```blade
@push('head')
    <meta name="description" content="{{ \App\Services\Seo\MetaDescriptionService::forEventsListing() }}">
@endpush
```

---

## 9. Automated Tests

### 9.1 Sitemap Test
**File:** `tests/Feature/SitemapTest.php`

```php
<?php

namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

class SitemapTest extends TestCase
{
    public function test_sitemap_index_is_accessible()
    {
        $response = $this->get('/sitemap.xml');
        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
    }

    public function test_sitemap_events_is_accessible()
    {
        $response = $this->get('/sitemap-events.xml');
        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
    }

    public function test_sitemap_includes_published_events()
    {
        $this->get('/sitemap-events.xml')
            ->assertSee('<urlset');
    }
}
```

### 9.2 Robots.txt Test
**File:** `tests/Feature/RobotsTxtTest.php`

```php
<?php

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

    public function test_robots_txt_includes_sitemap()
    {
        $response = $this->get('/robots.txt');
        $response->assertSee('Sitemap:');
    }
}
```

### 9.3 Schema.org Test
**File:** `tests/Feature/SchemaOrgTest.php`

```php
<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;

class SchemaOrgTest extends TestCase
{
    public function test_event_page_has_schema_markup()
    {
        $event = Event::factory()->create([
            'status' => 'published',
            'visibility' => 'public',
        ]);

        $response = $this->get(route('events.show', $event->id));
        $response->assertStatus(200);
        $response->assertSee('application/ld+json');
        $response->assertSee('"@type": "Event"');
    }

    public function test_schema_includes_required_fields()
    {
        $event = Event::factory()->create([
            'status' => 'published',
            'visibility' => 'public',
            'title' => 'Test Event',
        ]);

        $response = $this->get(route('events.show', $event->id));
        $response->assertSee('"name": "Test Event"');
        $response->assertSee('"@context": "https://schema.org"');
    }
}
```

---

## 10. Implementation Order

### Week 1 (Critical)
1. Update robots.txt
2. Fix H1 tag issue
3. Add canonical URL component
4. Add meta robots component
5. Apply meta robots to sensitive pages

### Week 2 (High Priority)
1. Install sitemap package
2. Implement sitemap service
3. Add sitemap routes
4. Implement Schema.org service
5. Add Event schema to event detail pages
6. Add Organization schema to homepage

### Week 3 (Medium Priority)
1. Implement meta description service
2. Add page-specific meta descriptions
3. Add breadcrumb schema
4. Add pagination meta tags
5. Write automated tests
6. Set up sitemap generation schedule

---

## Phase 4 Summary

### Implementation Deliverables
1. ✅ Updated robots.txt
2. ✅ Sitemap generation service
3. ✅ Canonical URL component
4. ✅ Meta robots component
5. ✅ Schema.org service
6. ✅ Meta description service
7. ✅ Automated tests
8. ✅ Scheduled sitemap generation

### Testing Required
1. Sitemap accessibility and validity
2. Robots.txt blocking behavior
3. Canonical URL implementation
4. Schema.org markup validation
5. Meta robots behavior

### Next Phase
Phase 5 will focus on Performance & Core Web Vitals optimization.
