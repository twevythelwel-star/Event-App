/**
 * EventBite Mobile Enhancements
 * Progressive enhancement for phones and tablets — every feature degrades gracefully:
 * nothing here is required for the page to work. Loaded deferred on every app page.
 *
 * Provides:
 *  - Dynamic viewport height (--app-viewport-height) that tracks mobile browser chrome
 *  - Scroll-reveal for .eb-reveal elements (IntersectionObserver, respects reduced motion)
 *  - Subtle haptic feedback on primary touch actions (navigator.vibrate, Android Chrome)
 *  - Mobile engagement analytics beacons to /mobile/engagement (bounded, throttled)
 */
(function () {
    'use strict';

    var reducedMotion = window.matchMedia
        ? window.matchMedia('(prefers-reduced-motion: reduce)')
        : { matches: false };

    /* ------------------------------------------------------------------ *
     * 1. Dynamic viewport height
     * Mobile browsers shrink/grow the visual viewport as the URL bar hides
     * and shows. Keep --app-viewport-height in sync so 100vh-based layouts
     * and sticky bars land correctly.
     * ------------------------------------------------------------------ */
    function syncViewportHeight() {
        var height = window.visualViewport
            ? window.visualViewport.height
            : window.innerHeight;
        document.documentElement.style.setProperty('--app-viewport-height', height + 'px');
    }

    syncViewportHeight();
    window.addEventListener('resize', syncViewportHeight, { passive: true });
    window.addEventListener('orientationchange', function () {
        // URL-bar settle happens a beat after orientationchange on iOS.
        window.setTimeout(syncViewportHeight, 120);
        window.setTimeout(syncViewportHeight, 350);
    });
    if (window.visualViewport) {
        window.visualViewport.addEventListener('resize', syncViewportHeight, { passive: true });
    }

    /* ------------------------------------------------------------------ *
     * 2. Scroll reveals
     * Elements with .eb-reveal fade/slide in once. The .js-reveal class on
     * <html> (added here) enables the hidden start state, so no-JS visitors
     * and reduced-motion users always see full content.
     * ------------------------------------------------------------------ */
    var revealEls = document.querySelectorAll('.eb-reveal');
    if (revealEls.length && 'IntersectionObserver' in window && !reducedMotion.matches) {
        document.documentElement.classList.add('js-reveal');
        var observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    entry.target.classList.add('eb-reveal--in');
                    observer.unobserve(entry.target);
                }
            });
        }, { rootMargin: '0px 0px -8% 0px', threshold: 0.05 });
        revealEls.forEach(function (el) { observer.observe(el); });
        // Safety net: never leave content hidden if the observer misfires.
        window.setTimeout(function () {
            revealEls.forEach(function (el) {
                if (!el.classList.contains('eb-reveal--in')) {
                    el.classList.add('eb-reveal--in');
                }
            });
        }, 4000);
    }

    /* ------------------------------------------------------------------ *
     * 3. Haptic feedback
     * A 10ms tick on meaningful taps (add to cart, ticket tier select,
     * quantity controls). Feature-detected; silent everywhere else.
     * ------------------------------------------------------------------ */
    function vibrate(pattern) {
        try {
            if (navigator.vibrate && !reducedMotion.matches) {
                navigator.vibrate(pattern);
            }
        } catch (e) { /* haptics are best-effort */ }
    }

    document.addEventListener('click', function (event) {
        var target = event.target && event.target.closest
            ? event.target.closest('[data-haptic], .eb-add-btn, .eb-qty-btn, .eb-tier-pass-row input[type="radio"], input[name="tier"], [data-qty]')
            : null;
        if (target) {
            vibrate(10);
        }
    }, { passive: true });

    /* ------------------------------------------------------------------ *
     * 4. Mobile engagement analytics
     * One 'view' beacon per page load (sampled), plus beacons for calendar
     * adds, shares and checkout steps. Fire-and-forget via sendBeacon; the
     * server validates and rate-limits. Disabled entirely with ?nomobile=1.
     * ------------------------------------------------------------------ */
    var analyticsUrl = '/mobile/engagement';
    var params = new URLSearchParams(window.location.search);
    var enabled = !params.has('nomobile');

    function deviceClass() {
        var coarse = window.matchMedia('(pointer: coarse)').matches;
        var small = window.matchMedia('(max-width: 640px)').matches;
        if (coarse && small) return 'phone';
        if (coarse) return 'tablet';
        return 'desktop';
    }

    function track(name, extra) {
        if (!enabled || !navigator.sendBeacon) return;
        try {
            var payload = JSON.stringify(Object.assign({
                event: name,
                path: window.location.pathname,
                device: deviceClass(),
            }, extra || {}));
            var blob = new Blob([payload], { type: 'application/json' });
            navigator.sendBeacon(analyticsUrl, blob);
        } catch (e) { /* analytics are best-effort */ }
    }

    if (enabled) {
        // Page view: once per session per path so refreshes don't inflate counts.
        try {
            var seenKey = 'eb-mobile-view:' + window.location.pathname;
            if (!window.sessionStorage.getItem(seenKey)) {
                window.sessionStorage.setItem(seenKey, '1');
                track('view');
            }
        } catch (e) {
            track('view');
        }

        document.addEventListener('click', function (event) {
            var el = event.target && event.target.closest ? event.target.closest('a,button') : null;
            if (!el) return;
            var href = el.getAttribute('href') || '';
            var label = (el.textContent || '').trim().toLowerCase();

            if (href.indexOf('calendar.ics') !== -1 || href.indexOf('/calendar/') !== -1) {
                track('calendar_add');
            }
            if (el.hasAttribute('onclick') && el.getAttribute('onclick').indexOf('shareCurrentEvent') !== -1) {
                track('share');
            }
            if (label.indexOf('share') !== -1 && el.closest('.detail-hero-nav, .eb-share, [data-share]')) {
                track('share');
            }
            if (el.matches('[data-track="checkout_step"]')) {
                track('checkout_step', { meta: el.getAttribute('data-step') || '' });
            }
        }, { passive: true });
    }
})();
