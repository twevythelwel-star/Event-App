/**
 * Lock-screen alerts opt-in (Settings → Notifications).
 *
 * A [data-webpush] block carries the server's VAPID public key and the subscribe URL. Turning alerts on asks the
 * browser for notification permission, subscribes through the already-registered service worker (/offline-sw.js)
 * and hands the subscription to the server; turning them off unsubscribes this browser only.
 */
(function () {
    'use strict';

    var root = document.querySelector('[data-webpush]');
    if (!root) {
        return;
    }
    var button = root.querySelector('[data-webpush-toggle]');
    var status = root.querySelector('[data-webpush-status]');
    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

    function say(text) {
        if (status) {
            status.textContent = text;
        }
    }

    if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
        say('This browser does not support lock-screen alerts. On iPhone, add EventBite to your Home Screen first.');
        if (button) {
            button.disabled = true;
        }
        return;
    }

    function keyBytes(base64url) {
        var padded = (base64url + '===='.slice((base64url.length + 3) % 4)).replace(/-/g, '+').replace(/_/g, '/');
        var raw = atob(padded);
        var bytes = new Uint8Array(raw.length);
        for (var i = 0; i < raw.length; i++) {
            bytes[i] = raw.charCodeAt(i);
        }
        return bytes;
    }

    function send(method, body) {
        return fetch(root.getAttribute('data-subscribe-url'), {
            method: method,
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify(body),
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('server');
            }
            return response;
        });
    }

    function render(subscribed) {
        root.setAttribute('data-subscribed', subscribed ? '1' : '0');
        if (button) {
            button.textContent = subscribed ? 'Turn off lock-screen alerts on this device' : 'Turn on lock-screen alerts on this device';
            button.disabled = false;
        }
        if (Notification.permission === 'denied') {
            say('Notifications are blocked for EventBite in this browser\'s site settings.');
        } else {
            say(subscribed ? 'On for this device: food ready, gate check-in and ticket changes.' : 'Off for this device.');
        }
    }

    function registration() {
        return navigator.serviceWorker.getRegistration('/').then(function (existing) {
            return existing || navigator.serviceWorker.register('/offline-sw.js', { scope: '/' });
        }).then(function () {
            return navigator.serviceWorker.ready;
        });
    }

    registration().then(function (reg) {
        return reg.pushManager.getSubscription();
    }).then(function (subscription) {
        render(Boolean(subscription));
    }).catch(function () {
        render(false);
    });

    if (!button) {
        return;
    }
    button.addEventListener('click', function () {
        button.disabled = true;
        var turningOn = root.getAttribute('data-subscribed') !== '1';

        registration().then(function (reg) {
            if (!turningOn) {
                return reg.pushManager.getSubscription().then(function (subscription) {
                    if (!subscription) {
                        return false;
                    }
                    var endpoint = subscription.endpoint;
                    return subscription.unsubscribe().then(function () {
                        return send('DELETE', { endpoint: endpoint });
                    }).then(function () {
                        return false;
                    });
                });
            }
            return Notification.requestPermission().then(function (permission) {
                if (permission !== 'granted') {
                    throw new Error('permission');
                }
                return reg.pushManager.subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: keyBytes(root.getAttribute('data-public-key')),
                });
            }).then(function (subscription) {
                return send('POST', subscription.toJSON()).then(function () {
                    return true;
                });
            });
        }).then(render).catch(function (error) {
            render(!turningOn);
            say(error && error.message === 'permission'
                ? 'Allow notifications for EventBite to turn lock-screen alerts on.'
                : 'Could not update lock-screen alerts. Please try again.');
        });
    });
})();
