/**
 * EventBite responsive utilities.
 *
 * The unified responsive design has ONE markup tree for every device — CSS
 * media queries do the adapting. This module only mirrors the canonical
 * breakpoints (public/css/10-responsive.css, docs/responsive-design.md) for
 * the rare script that genuinely needs to know the current viewport class
 * (e.g. choosing a chart density or a map control set). It never replaces
 * CSS: prefer media queries and the .eb-* responsive utilities first.
 *
 * Breakpoints (px): compact <=390, mobile <640, tablet 640–1023, desktop >=1024, wide >=1440.
 */
(function () {
    'use strict';

    var BREAKPOINTS = { compact: 390, mobile: 639, tablet: 1023, desktop: 1023, wide: 1439 };

    function viewportClass(width) {
        if (width <= BREAKPOINTS.compact) { return 'compact'; }
        if (width <= BREAKPOINTS.mobile) { return 'mobile'; }
        if (width <= BREAKPOINTS.tablet) { return 'tablet'; }
        if (width <= BREAKPOINTS.wide) { return 'desktop'; }
        return 'wide';
    }

    var listeners = [];
    var current = null;

    function publish() {
        var width = window.innerWidth || document.documentElement.clientWidth || 0;
        var next = viewportClass(width);
        if (next === current) { return; }
        current = next;
        document.documentElement.setAttribute('data-eb-viewport', next);
        var event = new CustomEvent('eb:breakpoint', { detail: { viewport: next, width: width } });
        listeners.forEach(function (cb) { cb(next, width); });
        window.dispatchEvent(event);
    }

    var EventBiteResponsive = {
        BREAKPOINTS: Object.freeze({ sm: 640, md: 768, lg: 1024, xl: 1440 }),

        /** Current viewport class: compact | mobile | tablet | desktop | wide */
        viewport: function () { return current || viewportClass(window.innerWidth || 0); },

        isBelow: function (px) { return (window.innerWidth || 0) < px; },
        isAtLeast: function (px) { return (window.innerWidth || 0) >= px; },
        isMobile: function () { return EventBiteResponsive.isBelow(640); },
        isTablet: function () { return EventBiteResponsive.isAtLeast(640) && EventBiteResponsive.isBelow(1024); },
        isDesktop: function () { return EventBiteResponsive.isAtLeast(1024); },

        /** Subscribe to viewport-class changes. cb(viewport, width). Returns an unsubscribe fn. */
        onChange: function (cb) {
            listeners.push(cb);
            return function () {
                listeners = listeners.filter(function (fn) { return fn !== cb; });
            };
        },

        /** matchMedia helper: fires cb(matches) now and on every change. */
        media: function (query, cb) {
            var mql = window.matchMedia(query);
            var handler = function () { cb(mql.matches); };
            if (mql.addEventListener) { mql.addEventListener('change', handler); }
            else if (mql.addListener) { mql.addListener(handler); }
            cb(mql.matches);
            return function () {
                if (mql.removeEventListener) { mql.removeEventListener('change', handler); }
                else if (mql.removeListener) { mql.removeListener(handler); }
            };
        },

        init: publish
    };

    window.EventBiteResponsive = EventBiteResponsive;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', publish);
    } else {
        publish();
    }
    var resizeTimer = null;
    window.addEventListener('resize', function () {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(publish, 120);
    });
    window.addEventListener('orientationchange', function () { setTimeout(publish, 120); });
})();
