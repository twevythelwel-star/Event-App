/**
 * EventBite performance monitor.
 *
 * Measures Core Web Vitals (FCP, LCP, CLS, INP via event timing, TTFB) plus a
 * rough TBT/TTI proxy, compares them against the budgets in
 * config/performance.php (injected as window.__eventBitePerf by the layout),
 * warns in the console when a budget is exceeded, and — for a sampled
 * fraction of page views — beacons one JSON report to the vitals endpoint.
 *
 * Progressive enhancement only: every failure path is silent, the page works
 * identically without it, and nothing here blocks the main thread.
 */
(function () {
    'use strict';

    var defaults = {
        enabled: true,
        sampleRate: 0.1,
        debugParams: ['perf_debug', 'lighthouse'],
        endpoint: '/performance/vitals',
        budgets: { fcp: 1500, lcp: 2500, cls: 0.1, fid: 100, tbt: 200, tti: 3500, ttfb: 800 },
    };
    var cfg = (typeof window.__eventBitePerf === 'object' && window.__eventBitePerf) || {};
    ['enabled', 'sampleRate', 'endpoint'].forEach(function (k) {
        if (cfg[k] === undefined) { cfg[k] = defaults[k]; }
    });
    cfg.budgets = Object.assign({}, defaults.budgets, cfg.budgets || {});
    cfg.debugParams = cfg.debugParams || defaults.debugParams;

    var metrics = {
        fcp: null,
        lcp: null,
        cls: 0,
        inp: null,
        ttfb: null,
        tbt: 0,
        longTasks: 0,
        tti: null,
        jsHeapUsed: null,
    };

    try {
        // First Contentful Paint from the paint timing entries.
        var paint = performance.getEntriesByType('paint');
        for (var i = 0; i < paint.length; i++) {
            if (paint[i].name === 'first-contentful-paint') {
                metrics.fcp = paint[i].startTime;
            }
        }

        if ('PerformanceObserver' in window) {
            // Largest Contentful Paint: the last entry before first input wins.
            var lcpEntries = [];
            try {
                new PerformanceObserver(function (list) {
                    lcpEntries = lcpEntries.concat(list.getEntries());
                    metrics.lcp = lcpEntries[lcpEntries.length - 1].startTime;
                }).observe({ type: 'largest-contentful-paint', buffered: true });
            } catch (e) { /* unsupported */ }

            // Cumulative Layout Shift (entries without recent input only).
            try {
                new PerformanceObserver(function (list) {
                    list.getEntries().forEach(function (entry) {
                        if (!entry.hadRecentInput) { metrics.cls += entry.value; }
                    });
                }).observe({ type: 'layout-shift', buffered: true });
            } catch (e) { /* unsupported */ }

            // Interaction to Next Paint (event timing); falls back to nothing
            // on browsers that only expose first-input.
            try {
                new PerformanceObserver(function (list) {
                    list.getEntries().forEach(function (entry) {
                        var dur = entry.duration || (entry.processingEnd - entry.startTime);
                        if (metrics.inp === null || dur > metrics.inp) { metrics.inp = dur; }
                    });
                }).observe({ type: 'event', buffered: true, durationThreshold: 16 });
            } catch (e) { /* unsupported */ }

            // Long tasks feed the TBT proxy and TTI estimate.
            try {
                new PerformanceObserver(function (list) {
                    list.getEntries().forEach(function (entry) {
                        metrics.longTasks++;
                        metrics.tbt += Math.max(0, entry.duration - 50);
                    });
                }).observe({ type: 'longtask', buffered: true });
            } catch (e) { /* unsupported */ }
        }

        // Navigation timing: TTFB and a TTI proxy (load + a quiet main thread).
        var nav = performance.getEntriesByType('navigation')[0];
        if (nav) {
            metrics.ttfb = nav.responseStart;
            metrics.tti = nav.loadEventEnd || nav.domContentLoadedEventEnd;
        }
    } catch (e) { /* timing APIs unavailable */ }

    function exceeded() {
        var b = cfg.budgets;
        var out = [];
        if (metrics.fcp !== null && metrics.fcp > b.fcp) { out.push('fcp'); }
        if (metrics.lcp !== null && metrics.lcp > b.lcp) { out.push('lcp'); }
        if (metrics.cls > b.cls) { out.push('cls'); }
        if (metrics.inp !== null && metrics.inp > (b.inp || 200)) { out.push('inp'); }
        if (metrics.ttfb !== null && metrics.ttfb > b.ttfb) { out.push('ttfb'); }
        if (metrics.tbt > b.tbt) { out.push('tbt'); }
        if (metrics.tti !== null && metrics.tti > b.tti) { out.push('tti'); }
        return out;
    }

    var reported = false;
    function report() {
        if (reported) { return; }
        reported = true;

        var over = exceeded();
        if (over.length && window.console && console.warn) {
            console.warn('[EventBite performance] Budget exceeded: ' + over.join(', ') +
                ' — ' + JSON.stringify({
                    fcp: metrics.fcp, lcp: metrics.lcp, cls: Math.round(metrics.cls * 1000) / 1000,
                    inp: metrics.inp, ttfb: metrics.ttfb, tbt: Math.round(metrics.tbt), tti: metrics.tti,
                }));
        }

        if (!cfg.enabled) { return; }

        var params = new URLSearchParams(window.location.search);
        var debug = cfg.debugParams.some(function (p) { return params.has(p); });
        if (!debug && Math.random() >= cfg.sampleRate) { return; }

        try {
            if (window.navigator && navigator.sendBeacon) {
                var blob = new Blob([JSON.stringify({
                    path: window.location.pathname,
                    metrics: {
                        fcp: metrics.fcp,
                        lcp: metrics.lcp,
                        cls: Math.round(metrics.cls * 1000) / 1000,
                        inp: metrics.inp,
                        ttfb: metrics.ttfb,
                        tbt: Math.round(metrics.tbt),
                        tti: metrics.tti,
                    },
                    exceeded: over,
                    connection: navigator.connection ? navigator.connection.effectiveType : null,
                    debug: debug,
                })], { type: 'application/json' });
                // sendBeacon cannot set headers; the endpoint accepts the CSRF
                // token as a query param for beacon posts.
                var token = document.querySelector('meta[name="csrf-token"]');
                var url = cfg.endpoint + (token ? '?_token=' + encodeURIComponent(token.content) : '');
                if (navigator.sendBeacon(url, blob)) { return; }
            }
            fetch(cfg.endpoint, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': (document.querySelector('meta[name="csrf-token"]') || {}).content || '',
                    'Accept': 'application/json',
                },
                body: JSON.stringify({ path: window.location.pathname, metrics: metrics, exceeded: over, debug: debug }),
                keepalive: true,
            }).catch(function () {});
        } catch (e) { /* reporting is best-effort */ }
    }

    // Report once the page is being hidden (covers bfcache navigations too).
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') { report(); }
    });
    window.addEventListener('pagehide', report);

    // Debug/testing handle.
    window.eventBitePerf = { metrics: metrics, report: report, budgets: cfg.budgets };
})();
