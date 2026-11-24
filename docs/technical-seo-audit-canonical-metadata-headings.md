# Technical SEO Audit - Canonical URLs, Metadata & Heading Hierarchy

**Audit Date:** 2026-11-14
**Auditor:** Senior Technical SEO Engineer / Laravel Architect
**Application:** EventBite - Laravel 13.38 / PHP 8.4

---

## 1. Canonical URLs Audit

### 1.1 Public Pages with Canonical Tags
**Status:** ⚠️ **PARTIAL** - Only 3 pages have canonical tags

**Pages WITH Canonical:**
1. ✅ Homepage (`welcome.blade.php`)
   ```blade
   @push('canonical')
       <x-canonical :url="config('app.url')" />
   @endpush
   ```

2. ✅ Events Listing (`events/index.blade.php`)
   ```blade
   @push('canonical')
       <x-canonical :url="route('events.index', request()->only(['q', 'kind', 'city']))" />
   @endpush
   ```

3. ✅ Event Detail (`events/show.blade.php`)
   ```blade
   @push('canonical')
       <x-canonical :url="route('events.show', $event->id)" />
   @endpush
   ```

---

### 1.2 Public Pages WITHOUT Canonical Tags
**Status:** ❌ **CRITICAL GAP** - Many public pages missing canonical

**Missing Canonical:**
1. ❌ Legal pages (`legal/show.blade.php`)
2. ❌ Legal jurisdictions (`legal/jurisdictions.blade.php`)
3. ❌ Legal jurisdiction detail (`legal/jurisdiction.blade.php`)
4. ❌ Mobile home (`mobile/home.blade.php`)
5. ❌ Mobile explore (`mobile/explore.blade.php`)
6. ❌ Mobile food experience (`mobile/food-experience.blade.php`)
7. ❌ Mobile event details (`mobile/event-details.blade.php`)
8. ❌ Locations catalog (API-only, not a page)

**Impact:**
- Duplicate content risk for mobile pages
- Legal pages may have versioning issues
- No canonical protection against parameter variations

---

### 1.3 Canonical URL Issues

#### A. HTTP vs HTTPS Inconsistency
**Status:** ⚠️ **CONCERN**

**Current:**
- Development: `http://127.0.0.1:8001`
- Production config: Unknown (APP_URL not configured)

**Issue:** No HTTPS enforcement, canonical URLs may use HTTP

**Recommendation:** Implement HTTPS redirect and ensure APP_URL uses HTTPS in production.

---

#### B. Trailing Slash Inconsistencies
**Status:** ⚠️ **UNKNOWN** - Need to verify server configuration

**Potential Issue:**
- `/events` vs `/events/` may be treated as different URLs
- Laravel typically redirects to non-trailing slash, but need verification

**Recommendation:** Verify server configuration for trailing slash handling.

---

#### C. Query Parameter Duplication
**Status:** ⚠️ **CONCERN**

**Current Implementation:**
```php
<x-canonical :url="route('events.index', request()->only(['q', 'kind', 'city']))" />
```

**Issues:**
1. ❌ Includes ALL query parameters in canonical
2. ❌ Tracking parameters (utm_*) may be included
3. ❌ Pagination parameters may be included
4. ❌ Sort parameters may be included

**Example Problem:**
- `/events?q=music&kind=concert&utm_source=google` 
- Canonical would include utm_source, which is wrong

**Recommendation:** Filter canonical parameters to only include meaningful ones:
```php
@php
    $canonicalParams = request()->only(['q', 'kind', 'city', 'page']);
    // Remove tracking parameters
    $canonicalParams = array_filter($canonicalParams, function($key) {
        return !str_starts_with($key, 'utm_') && !in_array($key, ['fbclid', 'gclid']);
    }, ARRAY_FILTER_USE_KEY);
@endphp
<x-canonical :url="route('events.index', $canonicalParams)" />
```

---

#### D. Pagination and Filtering Conflicts
**Status:** ⚠️ **CONCERN**

**Current:** Events listing canonical includes query parameters

**Issues:**
1. ❌ Page 1 vs page 2 both have canonical with parameters
2. ❌ Filtered results have canonical with filter parameters
3. ❌ No separate canonical for paginated pages

**Recommendation:**
- Page 1: Canonical to base URL
- Page 2+: Canonical to page-specific URL
- Filtered: Canonical to filtered URL (if meaningful)

**Implementation:**
```php
@php
    $page = request()->get('page', 1);
    $canonicalUrl = $page > 1 
        ? route('events.index', array_merge(request()->only(['q', 'kind', 'city']), ['page' => $page]))
        : route('events.index');
@endphp
<x-canonical :url="$canonicalUrl" />
```

---

#### E. Duplicate Event URLs
**Status:** ❌ **CRITICAL**

**Current:** Event URLs use numeric IDs: `/events/{id}`

**Issues:**
1. ❌ Numeric IDs don't contain keywords
2. ❌ Multiple IDs could theoretically point to same event (if slugs added later)
3. ❌ QR short links `/e/{code}` redirect to `/events/{id}` but not canonicalized

**Recommendation:**
1. Implement slug-based URLs: `/events/{slug}`
2. Add canonical to QR short link redirect target
3. Ensure QR links use 301 redirect with canonical

---

### 1.4 Mobile Page Canonical Strategy
**Status:** ❌ **CRITICAL GAP**

**Current:** Mobile pages (`/mobile/*`) have no canonical tags

**Issues:**
1. ❌ Duplicate content risk
2. ❌ Mobile pages may be indexed separately
3. ❌ No clear relationship to desktop versions

**Recommendation Options:**

**Option A: Canonical to Desktop**
```blade
<!-- mobile/home.blade.php -->
@push('canonical')
    <x-canonical :url="route('home')" />
@endpush
```

**Option B: Use Responsive Design Instead**
- Remove separate mobile routes
- Use responsive CSS for all pages
- Single canonical URL per page

**Option C: Mobile-First Indexing**
- Keep separate mobile routes
- Add `rel="alternate"` for mobile
- Add canonical to mobile version

**Recommendation:** Option A (canonical to desktop) for simplicity.

---

## 2. Metadata Audit

### 2.1 Title Tags
**Status:** ⚠️ **PARTIAL** - Present but needs optimization

**Current Implementation:**
- Uses `@section('title')` in child views
- Default: `'EventBite — Events, Tickets & Food'`

**Pages WITH Titles:**
1. ✅ Homepage: `'EventBite — Events, Food & Culture Across the U.S.'`
2. ✅ Events Listing: `'EventBite — Live Music, Food & Culture'`
3. ✅ Event Detail: `($event->title ?? 'Event Details') . ' — EventBite'`
4. ✅ Legal Pages: `$page['title'] . ' — EventBite'`
5. ⚠️ Mobile Home: `'EventBite — Discover Events, Food & Culture'`

**Issues:**
1. ❌ Event detail title doesn't include location/date
2. ❌ Brand name at end (should be at beginning for mobile)
3. ❌ No keyword optimization
4. ❌ Mobile titles may be too long

**Recommendations:**
- Event detail: `"Event Name | Date | City | EventBite"`
- Events listing: `"Events in [City] | Live Music, Food & Culture | EventBite"`
- Homepage: `"EventBite — Discover Events Across the U.S."`

---

### 2.2 Meta Descriptions
**Status:** ⚠️ **PARTIAL** - Some pages have descriptions

**Pages WITH Descriptions:**
1. ✅ Homepage: Dynamic via `MetaDescriptionService::forHomepage()`
2. ✅ Events Listing: Dynamic via `MetaDescriptionService::forEventsListing()`
3. ✅ Event Detail: Dynamic via `MetaDescriptionService::forEvent($event)`
4. ❌ Legal Pages: No meta description
5. ❌ Mobile Pages: No meta description

**Issues:**
1. ❌ Legal pages missing descriptions
2. ❌ Mobile pages missing descriptions
3. ❌ Default description is generic

**Recommendations:**
- Add descriptions to legal pages
- Add descriptions to mobile pages (or canonical to desktop)
- Optimize description length (150-160 characters)

---

### 2.3 Open Graph Metadata
**Status:** ❌ **CRITICAL GAP** - Minimal Open Graph implementation

**Current Implementation:**
```html
<meta property="og:site_name" content="EventBite">
<meta property="og:title" content="@yield('title', 'EventBite — Events, Tickets & Food')">
<meta property="og:image" content="{{ asset('images/brand/eventbite-wordmark.webp') }}">
<meta name="twitter:card" content="summary_large_image">
```

**Missing Open Graph Tags:**
1. ❌ `og:type` - not specified per page
2. ❌ `og:url` - not dynamic
3. ❌ `og:description` - not dynamic
4. ❌ `og:image:width` - not specified
5. ❌ `og:image:height` - not specified
6. ❌ `og:image:alt` - not specified
7. ❌ `og:locale` - not specified
8. ❌ `twitter:site` - not specified
9. ❌ `twitter:creator` - not specified
10. ❌ `twitter:image` - not separate from OG

**Issues:**
1. ❌ Using brand logo for all pages (should use page-specific images)
2. ❌ No image dimensions (required by Facebook)
3. ❌ No alt text on images
4. ❌ No Twitter-specific optimization
5. ❌ Event pages don't use event cover as OG image

**Recommendations:**
Implement page-specific Open Graph:
```blade
<!-- Event Detail -->
<meta property="og:type" content="event">
<meta property="og:url" content="{{ route('events.show', $event->id) }}">
<meta property="og:description" content="{{ Str::limit(strip_tags($event->description ?? ''), 160) }}">
<meta property="og:image" content="{{ $event->coverImage()->src ?? asset('images/brand/eventbite-wordmark.webp') }}">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:image:alt" content="{{ $event->title }}">
<meta property="og:locale" content="en_US">
<meta name="twitter:site" content="@eventbite">
<meta name="twitter:creator" content="@eventbite">
<meta name="twitter:description" content="{{ Str::limit(strip_tags($event->description ?? ''), 160) }}">
<meta name="twitter:image" content="{{ $event->coverImage()->src ?? asset('images/brand/eventbite-wordmark.webp') }}">
```

---

### 2.4 Twitter/X Card Metadata
**Status:** ❌ **CRITICAL GAP** - Only basic card type

**Current:**
```html
<meta name="twitter:card" content="summary_large_image">
```

**Missing:**
1. ❌ `twitter:site` - no Twitter handle
2. ❌ `twitter:creator` - no creator handle
3. ❌ `twitter:title` - not explicitly set
4. ❌ `twitter:description` - not set
5. ❌ `twitter:image` - not set separately
6. ❌ `twitter:image:alt` - not set

**Recommendation:** Implement full Twitter Card metadata for all public pages.

---

## 3. Heading Hierarchy Audit

### 3.1 H1 Analysis
**Status:** ⚠️ **PARTIAL** - H1 exists but needs verification

**Pages WITH H1:**
1. ✅ Homepage: Uses component-based heading (need to verify)
2. ✅ Events Listing: Uses component-based heading (need to verify)
3. ✅ Event Detail: Has `<h1>` tag (line 462)
   ```blade
   <h1 style="font-size: clamp(1.6rem, 2.5vw, 2.1rem); font-weight: 900; color: #FFFFFF; line-height: 1.2; margin: 0 0 8px; letter-spacing: -0.02em;">
       {{ $event->title }}
   </h1>
   ```

**Issues:**
1. ⚠️ Event detail H1 uses inline styles (should use CSS class)
2. ⚠️ Need to verify homepage/events listing H1
3. ❌ Legal pages may not have H1
4. ❌ Mobile pages may not have H1

**Recommendation:**
- Verify all public pages have exactly one H1
- Move inline styles to CSS classes
- Ensure H1 is descriptive and keyword-rich

---

### 3.2 H2-H6 Hierarchy
**Status:** ❌ **CRITICAL GAP** - Broken hierarchy on event detail

**Event Detail Page Current Structure:**
```
H1: Event title
H2: Event Description
H2: Event Highlights
H3: No tickets on sale
H3: Ticket tier names
H3: Menu Preview
H3: No food menu
H3: About this event
H3: Food pickup
H3: Accepted payment methods
H3: Fees and taxes
H3: Cancellations and refunds
H3: Food safety, allergen & alcohol compliance
H3: Share this event
H3: Photos
H3: Host Information
```

**Issues:**
1. ❌ "About this event" should be H2, not H3
2. ❌ Subsections under "About this event" should be H3, not H3
3. ❌ "Food pickup", "Payment methods", etc. should be H4 under "About this event"
4. ❌ "Photos" and "Host Information" should be H2, not H3
5. ❌ Missing H2 for "Tickets" section
6. ❌ Missing H2 for "Food Menu" section
7. ❌ Missing H2 for "Location & Venue" section

**Correct Structure Should Be:**
```html
<h1>{{ $event->title }}</h1>
<h2>Event Description</h2>
<h2>Event Highlights</h2>
<h2>Tickets</h2>
  <h3>{{ $tier['name'] }}</h3>
<h2>Food Menu</h2>
  <h3>Menu Preview</h3>
<h2>About This Event</h2>
  <h3>Food Pickup</h3>
  <h3>Payment Methods</h3>
  <h3>Fees and Taxes</h3>
  <h3>Cancellation Policy</h3>
  <h3>Food Safety & Compliance</h3>
<h2>Location & Venue</h2>
<h2>Photos</h2>
<h2>Host Information</h2>
```

---

### 3.3 Headings Used for Visual Styling Only
**Status:** ⚠️ **CONCERN**

**Issues:**
1. ⚠️ Some headings may be used for visual styling without semantic meaning
2. ⚠️ Inline styles on headings suggest styling-focused approach
3. ⚠️ Need to audit all headings for semantic correctness

**Recommendation:**
- Audit all headings to ensure they represent content structure
- Move styling to CSS classes
- Ensure heading levels match content hierarchy

---

## Summary

### Critical Issues
1. ❌ **Missing canonical tags** on legal pages, mobile pages
2. ❌ **No Open Graph optimization** - only basic tags, no page-specific data
3. ❌ **No Twitter Card optimization** - only card type specified
4. ❌ **Broken heading hierarchy** on event detail pages
5. ❌ **Query parameter duplication** in canonical URLs
6. ❌ **Mobile pages create duplicate content risk**

### High Priority Issues
1. ⚠️ **Missing meta descriptions** on legal and mobile pages
2. ⚠️ **Title tags need optimization** - brand name position, keyword inclusion
3. ⚠️ **Canonical URLs need parameter filtering**
4. ⚠️ **Pagination canonical strategy needed**
5. ⚠️ **Event URLs should use slugs** instead of numeric IDs

### Medium Priority Issues
1. ⚠️ **Legal pages need meta descriptions**
2. ⚠️ **Mobile pages need canonical strategy**
3. ⚠️ **Heading inline styles should be moved to CSS**
4. ⚠️ **Open Graph image dimensions needed**
5. ⚠️ **Twitter Card handles needed**

### Recommendations
1. **Immediate:** Add canonical tags to all public pages
2. **Week 1:** Implement Open Graph and Twitter Card metadata
3. **Week 2:** Fix heading hierarchy on event detail pages
4. **Week 3:** Implement slug-based URLs for events
5. **Week 4:** Optimize canonical URL parameter handling
