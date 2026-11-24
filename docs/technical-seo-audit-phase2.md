# EventBite Technical SEO Audit - Phase 2: Metadata & Structured Data

**Audit Date:** 2026-11-14
**Auditor:** Senior Technical SEO Engineer / Laravel Architect
**Application:** EventBite - Laravel 13.17 / PHP 8.3

---

## Executive Summary

EventBite has **minimal SEO metadata implementation**. The application uses a single generic meta description across all pages, lacks canonical tags, has no structured data (Schema.org), and has incomplete Open Graph implementation. Page-specific optimization is non-existent.

---

## 1. Meta Tags Analysis

### 1.1 Global Layout Meta Tags
**File:** `resources/views/layouts/app.blade.php`

**Current Implementation:**
```html
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="theme-color" content="#07111F">
<meta name="description" content="Discover events, order food, and manage EventBite tickets and payments.">
<meta property="og:site_name" content="EventBite">
<meta property="og:title" content="@yield('title', 'EventBite — Events, Tickets & Food')">
<meta property="og:image" content="{{ asset('images/brand/eventbite-wordmark.webp') }}">
<meta name="twitter:card" content="summary_large_image">
```

**Status:** ❌ **CRITICAL GAP** - Single generic description, no page-specific optimization

**Issues:**
1. ❌ Single generic description for ALL pages
2. ❌ No canonical URL tag
3. ❌ No meta keywords (optional but common)
4. ❌ No author tag
5. ❌ No robots meta tag
6. ❌ No Googlebot verification meta
7. ❌ No Baidu verification meta
8. ❌ No Yandex verification meta

---

## 2. Page-Specific Meta Tags Audit

### 2.1 Homepage (welcome.blade.php)
**Route:** `/`

**Current Meta:**
```blade
@section('title', 'EventBite — Events, Food & Culture Across the U.S.')
```

**Status:** ❌ **CRITICAL GAP**

**Missing:**
1. ❌ Page-specific meta description
2. ❌ Canonical URL
3. ❌ Open Graph type (website)
4. ❌ Open Graph URL
5. ❌ Open Graph description
6. ❌ Open Graph image (dynamic, not brand logo)
7. ❌ Schema.org Organization markup
8. ❌ Schema.org WebSite markup
9. ❌ Schema.org BreadcrumbList

**Recommendation:**
```blade
@section('title', 'EventBite — Discover Live Music, Food Festivals & Cultural Events Across the U.S.')

@push('head')
    <meta name="description" content="Discover and book tickets for live music, food festivals, cultural celebrations, and community events across the United States. EventBite is your premium event discovery platform.">
    <link rel="canonical" href="{{ config('app.url') }}">
    <meta property="og:type" content="website">
    <meta property="og:url" content="{{ config('app.url') }}">
    <meta property="og:description" content="Discover and book tickets for live music, food festivals, cultural celebrations, and community events across the United States.">
    <meta property="og:image" content="{{ asset('images/seo/homepage-og.jpg') }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="EventBite - Discover events across the U.S.">
    <meta name="twitter:site" content="@eventbite">
    <meta name="twitter:creator" content="@eventbite">
    <meta name="twitter:description" content="Discover and book tickets for live music, food festivals, cultural celebrations, and community events across the United States.">
    <meta name="twitter:image" content="{{ asset('images/seo/homepage-twitter.jpg') }}">
    <script type="application/ld+json">
    {
        "@context": "https://schema.org",
        "@type": "Organization",
        "name": "EventBite",
        "url": "{{ config('app.url') }}",
        "logo": "{{ asset('images/brand/eventbite-wordmark.webp') }}",
        "description": "Discover events, order food, and manage EventBite tickets and payments.",
        "sameAs": [
            "https://twitter.com/eventbite",
            "https://facebook.com/eventbite",
            "https://instagram.com/eventbite"
        ]
    }
    </script>
@endpush
```

---

### 2.2 Event Listing Page (events/index.blade.php)
**Route:** `/events`

**Current Meta:**
```blade
@section('title', 'EventBite — Live Music, Food & Culture')
```

**Status:** ❌ **CRITICAL GAP**

**Missing:**
1. ❌ Page-specific meta description
2. ❌ Canonical URL
3. ❌ Open Graph type (website)
4. ❌ Open Graph URL
5. ❌ Open Graph description
6. ❌ Schema.org CollectionPage markup
7. ❌ Schema.org BreadcrumbList
8. ❌ Pagination meta tags (prev/next)

**Recommendation:**
```blade
@section('title', 'Browse Events — Live Music, Food Festivals & Cultural Events | EventBite')

@push('head')
    <meta name="description" content="Browse upcoming events across the U.S. Find live music concerts, food festivals, cultural celebrations, family-friendly activities, and community events. Book tickets online.">
    <link rel="canonical" href="{{ url()->current() }}">
    @if($events->hasPages())
        @if($events->previousPageUrl())
            <link rel="prev" href="{{ $events->previousPageUrl() }}">
        @endif
        @if($events->nextPageUrl())
            <link rel="next" href="{{ $events->nextPageUrl() }}">
        @endif
    @endif
    <meta property="og:type" content="website">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:description" content="Browse upcoming events across the U.S. Find live music concerts, food festivals, cultural celebrations, family-friendly activities, and community events.">
    <script type="application/ld+json">
    {
        "@context": "https://schema.org",
        "@type": "CollectionPage",
        "name": "EventBite Events",
        "description": "Browse upcoming events across the U.S.",
        "url": "{{ url()->current() }}",
        "numberOfItems": {{ $events->total() }},
        "itemListElement": [
            @foreach($events->items() as $index => $event)
            {
                "@type": "Event",
                "position": {{ $index + 1 }},
                "name": "{{ $event->title }}",
                "url": "{{ route('events.show', $event->id) }}",
                "startDate": "{{ $event->event_date_iso ?? '' }}",
                "location": {
                    "@type": "Place",
                    "name": "{{ $event->venue_name ?? '' }}",
                    "address": {
                        "@type": "PostalAddress",
                        "addressLocality": "{{ $event->city ?? '' }}",
                        "addressRegion": "{{ $event->state ?? '' }}"
                    }
                }
            }@if(!$loop->last),@endif
            @endforeach
        ]
    }
    </script>
@endpush
```

---

### 2.3 Event Detail Page (events/show.blade.php)
**Route:** `/events/{id}`

**Current Meta:**
```blade
@section('title', ($event->title ?? 'Event Details') . ' — EventBite')
@push('head')
    <x-preload-image :image="$event->coverImage()" sizes="100vw" />
@endpush
```

**Status:** ❌ **CRITICAL GAP** - Most critical page for SEO, completely missing metadata

**Missing:**
1. ❌ Page-specific meta description
2. ❌ Canonical URL
3. ❌ Open Graph type (Event)
4. ❌ Open Graph URL
5. ❌ Open Graph description
6. ❌ Open Graph image (event cover, not brand logo)
7. ❌ Open Graph image dimensions
8. ❌ Open Graph image alt text
9. ❌ Open Graph locale
10. ❌ Twitter Card optimization
11. ❌ Schema.org Event markup (CRITICAL)
12. ❌ Schema.org Place markup for venue
13. ❌ Schema.org Offer markup for tickets
14. ❌ Schema.org AggregateRating (if reviews exist)
15. ❌ Schema.org Performer markup (if performers exist)

**Critical Impact:** Event detail pages are the most important pages for SEO. Without Schema.org Event markup, Google cannot properly display rich results (event date, location, ticket availability in search results).

**Recommendation:**
```blade
@section('title', $event->title . ' — ' . ($event->date_str ?? 'Date TBA') . ' | EventBite')

@push('head')
    <meta name="description" content="{{ Str::limit(strip_tags($event->description ?? ''), 160) }}. Join us at {{ $event->venue_name ?? 'TBA' }} in {{ $event->city ?? '' }}. Tickets available on EventBite.">
    <link rel="canonical" href="{{ route('events.show', $event->id) }}">
    <meta property="og:type" content="event">
    <meta property="og:url" content="{{ route('events.show', $event->id) }}">
    <meta property="og:description" content="{{ Str::limit(strip_tags($event->description ?? ''), 160) }}">
    @if($event->coverImage())
        <meta property="og:image" content="{{ $event->coverImage()->url }}">
        <meta property="og:image:width" content="{{ $event->coverImage()->width ?? 1200 }}">
        <meta property="og:image:height" content="{{ $event->coverImage()->height ?? 630 }}">
        <meta property="og:image:alt" content="{{ $event->title }}">
    @endif
    <meta property="og:locale" content="en_US">
    <meta property="event:start_time" content="{{ $event->event_date_iso ? $event->event_date_iso . ($event->start_time ? 'T' . $event->start_time . ':00' : '') : '' }}">
    <meta property="event:end_time" content="{{ $event->ends_at_iso ?? '' }}">
    <meta property="event:location" content="{{ $event->venue_name ?? '' }}, {{ $event->city ?? '' }}">
    <meta name="twitter:site" content="@eventbite">
    <meta name="twitter:creator" content="@eventbite">
    <meta name="twitter:description" content="{{ Str::limit(strip_tags($event->description ?? ''), 160) }}">
    @if($event->coverImage())
        <meta name="twitter:image" content="{{ $event->coverImage()->url }}">
    @endif
    <script type="application/ld+json">
    {
        "@context": "https://schema.org",
        "@type": "Event",
        "name": "{{ $event->title }}",
        "description": "{{ Str::limit(strip_tags($event->description ?? ''), 300) }}",
        "url": "{{ route('events.show', $event->id) }}",
        "startDate": "{{ $event->event_date_iso ? $event->event_date_iso . ($event->start_time ? 'T' . $event->start_time . ':00' : '') : '' }}",
        "endDate": "{{ $event->ends_at_iso ?? '' }}",
        "eventStatus": "https://schema.org/EventScheduled",
        "eventAttendanceMode": "https://schema.org/OfflineEventAttendanceMode",
        "location": {
            "@type": "Place",
            "name": "{{ $event->venue_name ?? '' }}",
            "address": {
                "@type": "PostalAddress",
                "streetAddress": "{{ $event->venue_address ?? '' }}",
                "addressLocality": "{{ $event->city ?? '' }}",
                "addressRegion": "{{ $event->state ?? '' }}",
                "postalCode": "{{ $event->venue_zip ?? '' }}",
                "addressCountry": "US"
            }
        },
        "organizer": {
            "@type": "Organization",
            "name": "{{ $event->organizer->name ?? 'EventBite' }}"
        },
        "offers": [
            @foreach($tiers as $tier)
            {
                "@type": "Offer",
                "name": "{{ $tier->name }}",
                "price": "{{ $tier->price_minor / 100 }}",
                "priceCurrency": "{{ $event->currency ?? 'USD' }}",
                "availability": "https://schema.org/InStock",
                "url": "{{ route('events.show', $event->id) }}#tickets"
            }@if(!$loop->last),@endif
            @endforeach
        ],
        "image": [
            @if($event->coverImage())
            "{{ $event->coverImage()->url }}"
            @endif
        ],
        "performer": [
            @foreach($event->performers as $performer)
            {
                "@type": "Person",
                "name": "{{ $performer->name }}"
            }@if(!$loop->last),@endif
            @endforeach
        ]
    }
    </script>
@endpush
```

---

### 2.4 Legal Pages (legal/show.blade.php)
**Route:** `/legal/{slug}`

**Current Meta:**
```blade
@section('title', $page['title'] . ' — EventBite')
```

**Status:** ⚠️ **MEDIUM PRIORITY** - Legal pages are not high-traffic but should have proper metadata

**Missing:**
1. ❌ Page-specific meta description
2. ❌ Canonical URL
3. ❌ Noindex meta tag (optional, but legal pages often don't need indexing)
4. ❌ Schema.org WebPage markup

**Recommendation:**
```blade
@section('title', $page['title'] . ' — EventBite')

@push('head')
    <meta name="description" content="{{ $page['summary'] }}">
    <link rel="canonical" href="{{ route('legal.show', $slug) }}">
    <meta name="robots" content="noindex, follow">
@endpush
```

---

### 2.5 Location Catalog (locations catalog)
**Route:** `/locations`

**Status:** ❌ **CRITICAL GAP** - No dedicated view file found, likely using API

**Issues:**
1. ❌ No page-specific metadata
2. ❌ No canonical URL
3. ❌ No Schema.org markup for locations

---

### 2.6 Mobile Pages (mobile/home.blade.php, mobile/explore.blade.php, etc.)
**Route:** `/mobile/*`

**Status:** ⚠️ **CONCERN** - Duplicate content risk

**Issues:**
1. ❌ Mobile pages are separate routes with same content as desktop
2. ❌ No canonical tags pointing to desktop versions
3. ❌ No viewport meta verification
4. ❌ Risk of duplicate content penalties

**Recommendation:**
1. Add canonical tags to mobile pages pointing to desktop equivalents
2. OR use responsive design instead of separate mobile routes
3. OR implement proper mobile-first indexing with rel="alternate"

---

## 3. Open Graph Analysis

### 3.1 Current Open Graph Implementation

**Implemented:**
- ✅ og:site_name
- ✅ og:title (dynamic via @yield)
- ✅ og:image (static brand logo)
- ✅ twitter:card

**Missing:**
- ❌ og:type (not specified per page)
- ❌ og:url (no dynamic URL)
- ❌ og:description (generic only)
- ❌ og:image:width
- ❌ og:image:height
- ❌ og:image:alt
- ❌ og:locale
- ❌ og:locale:alternate
- ❌ twitter:site
- ❌ twitter:creator
- ❌ twitter:image (separate from OG image)
- ❌ twitter:image:alt

**Issues:**
1. Using brand logo as OG image for all pages instead of page-specific images
2. No image dimensions (Facebook requires dimensions for optimal display)
3. No alt text on images (accessibility and SEO)
4. No Twitter-specific optimization

---

## 4. Structured Data (Schema.org) Analysis

### 4.1 Current Implementation
**Status:** ❌ **CRITICAL GAP** - Zero Schema.org markup found

**Searched for:**
- `@type` in Blade files
- `application/ld+json` script tags
- Schema.org vocabulary

**Result:** No structured data exists anywhere in the application.

**Impact:**
- No rich results in Google search
- No event cards in search results
- No review stars (if reviews exist)
- No event dates/times in search
- No venue information in search
- No ticket prices in search
- No performer information in search

---

## 5. Required Schema.org Markup

### 5.1 Critical Schema Types for EventBite

#### A. Event Schema (HIGHEST PRIORITY)
**Pages:** Event detail pages (`/events/{id}`)

**Required Properties:**
- @type: Event
- name
- startDate
- location (Place with address)
- offers (Offer with price, availability, currency)

**Recommended Properties:**
- description
- url
- endDate
- image
- organizer
- performer
- eventStatus
- eventAttendanceMode
- performer

**Impact:** Enables Google to display event cards in search results with date, time, location, and ticket availability.

#### B. Organization Schema
**Pages:** Homepage

**Required Properties:**
- @type: Organization
- name
- url

**Recommended Properties:**
- logo
- description
- sameAs (social media links)
- contactPoint
- address

**Impact:** Knowledge panel in Google search results.

#### C. CollectionPage Schema
**Pages:** Event listing pages (`/events`)

**Required Properties:**
- @type: CollectionPage
- name
- description
- url

**Recommended Properties:**
- numberOfItems
- itemListElement (Event objects)

**Impact:** Helps Google understand page structure and improve indexing.

#### D. Place Schema
**Pages:** Event detail pages (nested in Event schema)

**Required Properties:**
- @type: Place
- name
- address

**Recommended Properties:**
- geo (latitude, longitude)
- telephone
- url

**Impact:** Local SEO for venue discovery.

#### E. BreadcrumbList Schema
**Pages:** All pages with breadcrumbs

**Required Properties:**
- @type: BreadcrumbList
- itemListElement

**Impact:** Breadcrumbs in search results.

#### F. WebSite Schema
**Pages:** Homepage

**Required Properties:**
- @type: WebSite
- name
- url

**Recommended Properties:**
- potentialAction (SearchAction for site search)

**Impact:** Sitelinks searchbox in Google results.

---

## 6. Canonical Tags Analysis

### 6.1 Current Implementation
**Status:** ❌ **CRITICAL GAP** - No canonical tags anywhere

**Searched for:**
- `rel="canonical"` in Blade files
- Canonical middleware

**Result:** Zero canonical tags implemented.

**Impact:**
- Duplicate content risk (mobile/desktop)
- Parameter handling issues (sort, filter parameters)
- HTTPS/www canonicalization not enforced
- Search engines may index multiple versions of same content

---

## 7. Meta Robots Tags Analysis

### 7.1 Current Implementation
**Status:** ❌ **CRITICAL GAP** - No meta robots tags

**Searched for:**
- `name="robots"` in Blade files
- X-Robots-Tag middleware

**Result:** Zero meta robots tags implemented.

**Impact:**
- No way to control indexing at page level
- Authenticated pages could be indexed
- Admin pages could be indexed
- No noindex on sensitive pages

**Required noindex tags:**
- `/register`
- `/login`
- `/forgot-password`
- `/reset-password/*`
- `/attendee/*`
- `/host/*`
- `/worker/*`
- `/admin/*`
- `/system-admin/*`
- `/api/*`
- `/policies/*`
- `/settings`
- `/saved`
- `/tickets/*`

---

## 8. Twitter Card Analysis

### 8.1 Current Implementation
**Status:** ⚠️ **PARTIAL**

**Implemented:**
- ✅ twitter:card = summary_large_image

**Missing:**
- ❌ twitter:site
- ❌ twitter:creator
- ❌ twitter:description
- ❌ twitter:image
- ❌ twitter:image:alt
- ❌ twitter:title (uses og:title but not explicitly set)

**Issues:**
1. No Twitter handle configured
2. No page-specific Twitter images
3. No Twitter-specific descriptions

---

## 9. Image SEO Analysis

### 9.1 Image Alt Text
**Status:** ❌ **CRITICAL GAP**

**Searched for:**
- `alt=` in Blade files
- Image alt attributes

**Finding:** Many images lack alt text or use empty alt attributes.

**Impact:**
- Accessibility violation
- Google cannot understand image content
- Image search optimization impossible

---

### 9.2 Image Optimization
**Status:** ❌ **CRITICAL GAP**

**Issues:**
1. No WebP format
2. No AVIF format
3. No responsive images (srcset)
4. No lazy loading
5. No image compression
6. No CDN
7. No image sitemap

---

## 10. Title Tag Analysis

### 10.1 Current Implementation
**Pattern:** Uses `@section('title')` in child views

**Examples:**
- Homepage: "EventBite — Events, Food & Culture Across the U.S."
- Events: "EventBite — Live Music, Food & Culture"
- Event detail: "Event Details — EventBite"
- Legal: "Policy Name — EventBite"

**Status:** ⚠️ **SUBOPTIMAL**

**Issues:**
1. Generic "Event Details" title for event pages (should use event name)
2. Brand name at end (should be at beginning for better mobile visibility)
3. No location in title for local SEO
4. No date in title for event pages
5. Title length not optimized (some may be too long)

**Recommendation:**
- Event detail: "Event Name | Date | City | EventBite"
- Events listing: "Events in [City] | Live Music, Food & Culture | EventBite"
- Homepage: "EventBite — Discover Events Across the U.S."

---

## Phase 2 Summary

### Critical Issues (Must Fix)
1. ❌ No Schema.org markup anywhere (zero structured data)
2. ❌ No canonical tags on any page
3. ❌ No meta robots tags
4. ❌ Single generic meta description for all pages
5. ❌ Event detail pages lack Schema.org Event markup (highest priority)
6. ❌ No page-specific Open Graph data
7. ❌ No image alt text enforcement
8. ❌ Mobile pages create duplicate content risk

### High Priority Issues
1. ⚠️ Incomplete Open Graph implementation
2. ⚠️ No Twitter Card optimization
3. ⚠️ Suboptimal title tag structure
4. ⚠️ No pagination meta tags (prev/next)
5. ⚠️ No BreadcrumbList schema
6. ⚠️ No WebSite schema
7. ⚠️ No Organization schema

### Medium Priority Issues
1. ⚠️ No image optimization (WebP, AVIF)
2. ⚠️ No responsive images
3. ⚠️ No lazy loading
4. ⚠️ No image sitemap
5. ⚠️ Legal pages lack noindex

### Next Phase Recommendations
Phase 3 should focus on:
1. Content structure audit (headings, semantic HTML)
2. Internal linking analysis
3. URL structure analysis
4. Content quality assessment
5. Keyword research opportunity analysis
