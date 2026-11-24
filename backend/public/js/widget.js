/**
 * EventBite embeddable widget tracker.
 * Include on any page (or inside the embed itself):
 *   <script src="https://your-domain/js/widget.js" data-event="EVENT_ID" async></script>
 * It records an impression once and clicks on tracked CTAs. Works standalone inside the
 * /widgets/{event}/embed iframe too (data-track supplies the beacon URL there).
 */
(function () {
    'use strict';
    var script = document.currentScript;
    if (!script) return;
    var eventId = script.getAttribute('data-event');
    var trackUrl = script.getAttribute('data-track');
    if (!eventId && !trackUrl) return;
    if (!trackUrl) {
        trackUrl = '/widgets/' + encodeURIComponent(eventId) + '/track';
    }

    function send(type) {
        try {
            var body = JSON.stringify({ type: type });
            if (navigator.sendBeacon) {
                navigator.sendBeacon(trackUrl, new Blob([body], { type: 'application/json' }));
            } else {
                fetch(trackUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: body,
                    keepalive: true,
                    credentials: 'omit',
                });
            }
        } catch (e) { /* tracking must never break the host page */ }
    }

    // One impression per page view.
    if (!window.__ebWidgetImpressed) {
        window.__ebWidgetImpressed = true;
        send('impression');
    }

    // Clicks on anything linking out to the event page.
    document.addEventListener('click', function (event) {
        var link = event.target && event.target.closest ? event.target.closest('a[href]') : null;
        if (link && /\/events\//.test(link.getAttribute('href') || '')) {
            send('click');
        }
    }, true);
})();
