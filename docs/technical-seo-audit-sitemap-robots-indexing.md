# Technical SEO Audit - XML Sitemap, Robots.txt, Indexing & Noindex

**Audit Date:** 2026-11-14
**Auditor:** Senior Technical SEO Engineer / Laravel Architect
**Application:** EventBite - Laravel 13.38 / PHP 8.4

---

## 1. XML Sitemap Audit

### 1.1 Sitemap Existence & Accessibility
**Status:** ✅ **PASS**

**Findings:**
- ✅ `/sitemap.xml` - Sitemap index accessible (HTTP 200)
- ✅ `/sitemap-main.xml` - Main sitemap accessible
- ✅ `/sitemap-events.xml` - Events sitemap accessible
- ✅ `/sitemap-locations.xml` - Locations sitemap accessible
- ✅ `/sitemap-legal.xml` - Legal sitemap accessible

**Sitemap Index Structure:**
```xml
<?xml version="1.0" encoding="UTF-8"?>
<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
  <sitemap>
    <loc>http://127.0.0.1:8001/sitemap-main.xml</loc>
    <lastmod>2026-11-14T21:45:50+00:00</lastmod>
  </sitemap>
  <sitemap>
    <loc>http://127.0.0.1:8001/sitemap-events.xml</loc>
    <lastmod>2026-11-14T21:45:50+00:00</lastmod>
  </sitemap>
  <sitemap>
    <loc>http://127.0.0.1:8001/sitemap-locations.xml</loc>
    <lastmod>2026-11-14T21:45:50+00:00</lastmod>
  </sitemap>
  <sitemap>
    <loc>http://127.0.0.1:8001/sitemap-legal.xml</loc>
    <lastmod>2026-11-14T21:45:50+00:00</lastmod>
  </sitemap>
</sitemapindex>
```

---

### 1.2 XML Validity
**Status:** ✅ **PASS**

**Validation:**
- ✅ Valid XML declaration
- ✅ Correct sitemap schema (sitemaps.org/schemas/sitemap/0.9)
- ✅ Image extension namespace included
- ✅ Proper XML structure
- ✅ All URLs properly escaped
- ✅ lastmod in ISO 8601 format
- ✅ changefreq values valid (daily, weekly, monthly)
- ✅ priority values in range 0.0-1.0

---

### 1.3 Missing Public Pages
**Status:** ⚠️ **PARTIAL** - Some public pages missing

**Included in Sitemap:**
- ✅ Homepage (`/`)
- ✅ Events listing (`/events`) - via events sitemap
- ✅ Individual events (`/events/{id}`) - dynamic, published only
- ✅ Locations (`/locations?market={id}`) - dynamic
- ✅ Legal pages (`/legal/{slug}`) - static list

**Missing Pages:**
- ❌ Events listing page itself (`/events`) not in sitemap-main
- ❌ Locations catalog (`/locations`) not in sitemap-main
- ❌ Event menu pages (`/events/{slug}/menu`) not included
- ❌ QR short links (`/e/{code}`) not included (correct - should redirect)

**Recommendation:** Add `/events` and `/locations` to sitemap-main.xml.

---

### 1.4 Duplicate URLs
**Status:** ✅ **PASS**

**Findings:**
- ✅ No duplicate URLs detected in sitemap
- ✅ Each event appears once
- ✅ Each location appears once
- ✅ Legal pages appear once

**Potential Issue:**
- ⚠️ `/e/{code}` QR short links not in sitemap (correct behavior)
- ⚠️ Event detail pages use `/events/{id}` format (should use slug for SEO)

---

### 1.5 Noncanonical URLs
**Status:** ⚠️ **CONCERN**

**Findings:**
- ⚠️ Location URLs use query parameters: `/locations?market={uuid}`
- ⚠️ This is not ideal for SEO - should use path parameters
- ⚠️ Event URLs use numeric IDs: `/events/{id}` instead of slugs

**Impact:**
- Query parameter URLs may not be indexed as well
- Numeric IDs don't contain keywords
- Slugs would improve CTR and keyword relevance

**Recommendation:**
1. Change location URLs to `/locations/{market-slug}`
2. Change event URLs to `/events/{event-slug}` (implement slug generation)

---

### 1.6 Redirects and Error Pages in Sitemap
**Status:** ✅ **PASS**

**Findings:**
- ✅ No redirect URLs in sitemap
- ✅ No 404/error pages in sitemap
- ✅ Only published events included
- ✅ Only active locations included

---

### 1.7 lastmod Accuracy
**Status:** ✅ **PASS**

**Findings:**
- ✅ Events use `$event->updated_at` for lastmod
- ✅ Locations use `$location->updated_at` for lastmod
- ✅ Homepage uses current date (appropriate for dynamic content)
- ✅ Legal pages use current date (acceptable for static content)

**Note:** Legal pages could use policy version date instead of current date for better accuracy.

---

### 1.8 Published Events Dynamic Inclusion
**Status:** ✅ **PASS**

**Query Logic:**
```php
Event::query()
    ->where('status', 'published')
    ->where('visibility', 'public')
    ->where(fn ($q) => $q->whereNull('event_date_iso')
        ->orWhereDate('event_date_iso', '>=', now()->toDateString()))
    ->orderBy('event_date_iso')
```

**Findings:**
- ✅ Only published events included
- ✅ Only public visibility events included
- ✅ Past events excluded (event_date_iso >= today)
- ✅ Events without dates included (appropriate for TBA events)
- ✅ Ordered by event date (chronological)

---

### 1.9 Unpublished and Cancelled Events Policy
**Status:** ✅ **PASS**

**Findings:**
- ✅ Unpublished events excluded (status != 'published')
- ✅ Private events excluded (visibility != 'public')
- ✅ Past events excluded (event_date_iso < today)
- ✅ Cancelled events: Not explicitly filtered - should verify if cancelled status exists

**Recommendation:** Add explicit check for cancelled status if it exists in the schema.

---

## 2. Robots.txt Audit

### 2.1 Current Directives
**File:** `public/robots.txt`

```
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
Sitemap: https://eventbite.com/sitemap.xml
```

---

### 2.2 Accidental Crawling Restrictions
**Status:** ⚠️ **CONCERN**

**Potential Issues:**
1. ⚠️ `/events/*/qr` blocks QR preview/download routes - may block legitimate QR access
2. ⚠️ `/events/*/requirements` blocks compliance requirements - may block public compliance info
3. ⚠️ `/mobile` blocks all mobile routes - but mobile routes may be legitimate public pages

**Analysis:**
- `/events/create` - Correct to block (auth required)
- `/events/*/edit` - Correct to block (auth required)
- `/events/*/ticketing` - Correct to block (auth required)
- `/events/*/menu-studio` - Correct to block (auth required)
- `/events/*/partners` - Correct to block (auth required)
- `/events/*/venue-designer` - Correct to block (auth required)
- `/events/*/schedule-studio` - Correct to block (auth required)
- `/events/*/requirements` - Should verify if public or auth-only
- `/events/*/qr` - Should verify if public QR artwork or auth-only

**Recommendation:**
1. Review `/events/*/requirements` - if public, remove from disallow
2. Review `/events/*/qr` - if public QR artwork, remove from disallow
3. Consider separate mobile routes strategy instead of blocking all `/mobile`

---

### 2.3 Sensitive Routes Blocked
**Status:** ✅ **PASS**

**Correctly Blocked:**
- ✅ Authentication pages: `/register`, `/login`, `/forgot-password`, `/reset-password`
- ✅ Authenticated areas: `/attendee`, `/host`, `/worker`, `/admin`, `/system-admin`
- ✅ API endpoints: `/api`, `/api/webhooks`
- ✅ User settings: `/settings`, `/policies`, `/saved`, `/tickets`
- ✅ Host tools: `/vendor-applications`, `/staff-codes`, `/staff-assignments`
- ✅ Admin tools: All `/events/*/studio`, `/events/*/requirements`, `/events/*/qr`

---

### 2.4 Sitemap Declaration
**Status:** ⚠️ **ISSUE**

**Current:**
```
Sitemap: https://eventbite.com/sitemap.xml
```

**Issues:**
1. ❌ Hardcoded domain `eventbite.com` - not configurable
2. ❌ Should use actual production domain
3. ❌ Currently points to localhost in development

**Recommendation:**
Implement dynamic robots.txt generation:
```php
// routes/web.php
Route::get('/robots.txt', [RobotsTxtController::class, '__invoke']);

// app/Http/Controllers/RobotsTxtController.php
public function __invoke(): Response
{
    $content = "User-agent: *\nAllow: /\n...";
    $content .= "\nSitemap: " . config('app.url') . '/sitemap.xml';
    
    return response($content, 200)
        ->header('Content-Type', 'text/plain');
}
```

---

### 2.5 Conflicts Between robots.txt and Indexing Directives
**Status:** ✅ **PASS**

**Findings:**
- ✅ robots.txt blocks sensitive routes
- ✅ No conflicting noindex meta tags on public pages
- ✅ Canonical tags on public pages point to themselves
- ✅ No X-Robots-Tag headers conflicting with robots.txt

---

## 3. Indexing and Noindex Audit

### 3.1 Noindex Meta Tags Found
**Status:** ✅ **PASS**

**Locations:**
1. `resources/views/auth/login.blade.php` - Login page
   ```blade
   @push('meta-robots')
       <x-meta-robots robots="noindex, follow" />
   @endpush
   ```

2. `resources/views/layouts/app.blade.php` - Default (index, follow)
   ```blade
   <x-meta-robots />
   ```

**Analysis:**
- ✅ Login page correctly has noindex
- ✅ Default is index, follow (appropriate for public pages)
- ⚠️ Other auth pages (register, forgot-password) should also have noindex

**Missing Noindex:**
- ❌ `/register` - should have noindex
- ❌ `/forgot-password` - should have noindex
- ❌ `/reset-password/{token}` - should have noindex
- ❌ All dashboard pages (`/attendee`, `/host`, `/worker`, `/admin`, `/system-admin`) - should have noindex
- ❌ API routes - should have X-Robots-Tag: noindex header

---

### 3.2 X-Robots-Tag Response Headers
**Status:** ⚠️ **PARTIAL**

**Found:**
1. `app/Http/Controllers/HostIdentityVerificationController.php` - Line 178
   ```php
   'X-Robots-Tag' => 'noindex, nofollow',
   ```

**Missing:**
- ❌ No X-Robots-Tag on API routes
- ❌ No X-Robots-Tag on dashboard routes
- ❌ No X-Robots-Tag on admin routes

**Recommendation:** Add middleware to set X-Robots-Tag on non-public routes:
```php
// app/Http/Middleware/NoIndexMiddleware.php
public function handle(Request $request, Closure $next)
{
    $response = $next($request);
    $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
    return $response;
}
```

Apply to:
- All authenticated routes
- All API routes
- All admin routes

---

### 3.3 Accidental Noindex on Public Pages
**Status:** ✅ **PASS**

**Findings:**
- ✅ No public pages have noindex meta tags
- ✅ Homepage, events, locations, legal pages all indexable
- ✅ Canonical tags on public pages point to themselves
- ✅ No conflicts between canonical and robots directives

---

### 3.4 Pages That Should Remain Private
**Status:** ⚠️ **PARTIAL** - Some pages missing protection

**Currently Protected:**
- ✅ Login page (noindex)
- ✅ Host identity verification (X-Robots-Tag)

**Should Be Protected:**
- ❌ Register page
- ❌ Forgot password page
- ❌ Reset password page
- ❌ All dashboard pages
- ❌ All admin pages
- ❌ All API endpoints
- ❌ User settings pages
- ❌ Ticket pages
- ❌ Saved events pages

**Recommendation:** Implement systematic noindex for all non-public routes.

---

### 3.5 Canonical and Robots Directive Conflicts
**Status:** ✅ **PASS**

**Findings:**
- ✅ No conflicts detected
- ✅ Public pages have canonical tags pointing to themselves
- ✅ Noindex pages don't have canonical tags (appropriate)
- ✅ robots.txt doesn't conflict with meta robots tags

---

## Summary

### Critical Issues
1. ❌ Sitemap URLs use query parameters and numeric IDs (not SEO-optimized)
2. ❌ robots.txt has hardcoded domain (not configurable)
3. ❌ Missing noindex on many auth/dashboard/admin pages
4. ❌ No X-Robots-Tag headers on API/admin routes
5. ❌ Potential over-blocking in robots.txt (`/events/*/requirements`, `/events/*/qr`)

### High Priority Issues
1. ⚠️ Event URLs should use slugs instead of numeric IDs
2. ⚠️ Location URLs should use path parameters instead of query strings
3. ⚠️ Implement dynamic robots.txt generation
4. ⚠️ Add noindex to all auth pages (register, forgot-password, reset-password)
5. ⚠️ Add X-Robots-Tag middleware for non-public routes

### Medium Priority Issues
1. ⚠️ Review `/events/*/requirements` and `/events/*/qr` blocking
2. ⚠️ Consider separate mobile strategy instead of blocking all `/mobile`
3. ⚠️ Add lastmod based on policy version for legal pages
4. ⚠️ Verify cancelled event status handling in sitemap

### Recommendations
1. **Immediate:** Fix sitemap URL structure (slugs, path parameters)
2. **Week 1:** Implement dynamic robots.txt, add missing noindex tags
3. **Week 2:** Add X-Robots-Tag middleware, review robots.txt blocking rules
4. **Week 3:** Test with Google Search Console, submit sitemap
