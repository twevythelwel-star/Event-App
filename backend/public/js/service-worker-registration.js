/**
 * EventBite service worker registration.
 *
 * Registers /offline-sw.js (scope '/') once the page has loaded, so the offline shell cache is warm before the
 * user needs it. The worker itself never caches API calls or scan data — those live encrypted in IndexedDB
 * (see resources/js/offline-storage.js). Registration is skipped on insecure origins other than localhost,
 * where service workers are not allowed anyway.
 */
(function () {
    'use strict';

    if (typeof navigator === 'undefined' || !('serviceWorker' in navigator)) {
        return;
    }

    var isLocal = window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1';
    if (window.location.protocol !== 'https:' && !isLocal) {
        return;
    }

    var refreshing = false;
    // Only auto-reload when an update replaces an existing controller — never on first install.
    var hadController = !!(navigator.serviceWorker && navigator.serviceWorker.controller);

    function showUpdateBanner() {
        if (document.getElementById('eb-update-banner')) { return; }
        var banner = document.createElement('div');
        banner.id = 'eb-update-banner';
        banner.setAttribute('role', 'status');
        banner.style.cssText = 'position:fixed;left:50%;bottom:1rem;transform:translateX(-50%);z-index:9999;' +
            'display:flex;align-items:center;gap:.75rem;max-width:min(92vw,26rem);padding:.7rem .9rem;' +
            'background:#0f172a;border:1px solid #334155;border-radius:14px;color:#e2e8f0;' +
            'font:600 .85rem/1.3 Inter,system-ui,sans-serif;box-shadow:0 12px 32px rgba(0,0,0,.45)';
        banner.innerHTML =
            '<img src="/icons/eventbite-app-64.png" alt="" width="32" height="32" ' +
            'style="width:32px;height:32px;border-radius:8px;flex:none">' +
            '<span style="flex:1">A new version of EventBite is ready.</span>' +
            '<button type="button" data-eb-update-refresh ' +
            'style="appearance:none;border:0;border-radius:10px;background:#c7ff45;color:#07111F;' +
            'font:700 .8rem/1 Inter,system-ui,sans-serif;padding:.55rem .8rem;cursor:pointer">' +
            'Refresh</button>';
        banner.querySelector('[data-eb-update-refresh]').addEventListener('click', function () {
            window.location.reload();
        });
        document.body.appendChild(banner);
    }

    function register() {
        navigator.serviceWorker.register('/offline-sw.js', { scope: '/' })
            .then(function (registration) {
                // Pick up a new worker version the next time the page is opened (the SW skips waiting on install).
                document.addEventListener('visibilitychange', function () {
                    if (document.visibilityState === 'visible' && registration.waiting) {
                        registration.waiting.postMessage({ type: 'SKIP_WAITING' });
                    }
                });

                // Branded "update available" prompt when a new worker is waiting.
                if (registration.waiting && navigator.serviceWorker.controller) {
                    showUpdateBanner();
                }
                registration.addEventListener('updatefound', function () {
                    var worker = registration.installing;
                    if (!worker) { return; }
                    worker.addEventListener('statechange', function () {
                        if (worker.state === 'installed' && navigator.serviceWorker.controller) {
                            showUpdateBanner();
                        }
                    });
                });
            })
            .catch(function (error) {
                // Offline or unsupported: the app works online-only, so this is not fatal.
                if (window.console && console.debug) {
                    console.debug('Service worker registration failed:', error);
                }
            });

        // Once an updated worker takes control, reload so the fresh shell is served.
        navigator.serviceWorker.addEventListener('controllerchange', function () {
            if (refreshing || !hadController) { return; }
            refreshing = true;
            window.location.reload();
        });
    }

    if (document.readyState === 'complete') {
        register();
    } else {
        window.addEventListener('load', register, { once: true });
    }
})();
