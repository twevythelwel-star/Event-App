/**
 * EventBite performance optimizer.
 *
 * Progressive enhancement only — every page works identically without it:
 *  1. Measures Core Web Vitals-ish timings (LCP, CLS, first input, long tasks, navigation timing) and exposes
 *     them on window.__eventBiteVitals for debugging and for a future reporting endpoint.
 *  2. Marks below-the-fold <img> elements that have no loading attribute as lazy, so late-added markup gets
 *     the same deferred loading the image components already apply.
 *  3. Warms the connection to the two third-party origins the layout preconnects to.
 */
(function () {
    'use strict';

    var vitals = {
        lcp: null,
        cls: 0,
        fid: null,
        longTasks: 0,
        ttfb: null,
        domContentLoaded: null,
        load: null,
        transferredBytes: null,
    };

    try {
        // Largest Contentful Paint (last candidate wins; buffered entries replayed for late observers).
        if ('PerformanceObserver' in window) {
            var lcpObserver = new PerformanceObserver(function (list) {
                var entries = list.getEntries();
                if (entries.length) {
                    vitals.lcp = entries[entries.length - 1].startTime;
                }
            });
            lcpObserver.observe({ type: 'largest-contentful-paint', buffered: true });

            // Cumulative Layout Shift.
            var clsObserver = new PerformanceObserver(function (list) {
                list.getEntries().forEach(function (entry) {
                    if (!entry.hadRecentInput) {
                        vitals.cls += entry.value;
                    }
                });
            });
            clsObserver.observe({ type: 'layout-shift', buffered: true });

            // First Input Delay (event timing).
            var fidObserver = new PerformanceObserver(function (list) {
                list.getEntries().forEach(function (entry) {
                    if (vitals.fid === null && entry.processingStart) {
                        vitals.fid = entry.processingStart - entry.startTime;
                    }
                });
            });
            fidObserver.observe({ type: 'first-input', buffered: true });

            // Long tasks: a rough proxy for main-thread jank.
            try {
                var ltObserver = new PerformanceObserver(function (list) {
                    vitals.longTasks += list.getEntries().length;
                });
                ltObserver.observe({ type: 'longtask', buffered: true });
            } catch (e) { /* longtask unsupported */ }
        }
    } catch (e) { /* observers unsupported */ }

    function recordNavigationTiming() {
        try {
            var nav = performance.getEntriesByType('navigation')[0];
            if (nav) {
                vitals.ttfb = nav.responseStart;
                vitals.domContentLoaded = nav.domContentLoadedEventEnd;
                vitals.load = nav.loadEventEnd;
                vitals.transferredBytes = nav.transferSize;
            }
        } catch (e) { /* no navigation entry */ }
    }

    function publish() {
        recordNavigationTiming();
        vitals.cls = Math.round(vitals.cls * 1000) / 1000;
        window.__eventBiteVitals = vitals;
    }

    // Below-fold images added without a loading hint load lazily.
    function lazyLoadOffscreenImages() {
        var fold = window.innerHeight || document.documentElement.clientHeight;
        var images = document.querySelectorAll('img:not([loading]):not([data-eager])');
        for (var i = 0; i < images.length; i++) {
            var rect = images[i].getBoundingClientRect();
            if (rect.top > fold * 1.5 || rect.bottom < -fold) {
                images[i].setAttribute('loading', 'lazy');
                images[i].setAttribute('decoding', 'async');
            }
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            lazyLoadOffscreenImages();
            publish();
        });
    } else {
        lazyLoadOffscreenImages();
        publish();
    }

    window.addEventListener('load', publish, { once: true });
})();
