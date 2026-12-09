/*
 * EventBite — CSP-safe delegated actions.
 *
 * Replaces inline on*="..." attributes so script-src can run without 'unsafe-inline'.
 * Markup contract:
 *   data-csp-click="action"            click handler
 *   data-csp-change="action"           change handler
 *   data-csp-input="action"            input handler
 *   data-csp-submit="action"           submit handler (preventDefault is always applied first)
 *   data-csp-load="action"             resource load (capture phase — load doesn't bubble)
 *   data-csp-error="action"            resource error (capture phase)
 *   data-csp-args='["a", 1]'           JSON array of arguments, spread into the call
 *   data-csp-target="#id"              element the action acts on
 *   data-csp-closest=".selector"       closest() target for remove actions
 *   data-csp-copy="text to copy"       overrides clipboard text (else el.value/textContent)
 *   data-csp-copied="Copied"           label to set after copying
 *   data-csp-fallback="/img.png"       fallback src for img.fallback
 *
 * The handler is invoked as fn.apply(element, args) — `this` is the element and the
 * JSON args are spread, so existing signatures like selectCategory('music') keep working.
 * Actions resolve to a built-in below first, then a global function of that name
 * (top-level `function` declarations and window.* assignments in nonce'd inline
 * scripts are reachable).
 */
(function () {
    'use strict';

    var builtins = {
        'form.submit': function () {
            var form = this.form || this.closest('form');
            if (form) { form.submit(); }
        },
        'form.request-submit': function () {
            var form = this.form || this.closest('form');
            if (form && form.requestSubmit) { form.requestSubmit(); }
        },
        'prevent': function () {},
        'noop': function () {},
        'print': function () { window.print(); },
        'reload': function () { window.location.reload(); },
        'history.back': function () { window.history.back(); },
        'select': function () { if (this.select) { this.select(); } },
        'focus': function () { if (this.focus) { this.focus(); } },
        'copy': function () {
            var el = this;
            var text = el.dataset.cspCopy !== undefined ? el.dataset.cspCopy : (el.value !== undefined && el.value !== null ? el.value : el.textContent);
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(function () {
                    if (el.dataset.cspCopied) { el.textContent = el.dataset.cspCopied; }
                });
            }
        },
        'stylesheet.swap': function () { this.media = 'all'; },
        'dom.hide': function () {
            var target = this.dataset.cspTarget;
            var t = null;
            if (target) {
                t = (target.charAt(0) === '#' || target.charAt(0) === '.')
                    ? document.querySelector(target)
                    : document.getElementById(target);
            }
            if (t) { t.style.display = 'none'; }
        },
        'dom.remove-closest': function () {
            var sel = this.dataset.cspClosest;
            var t = sel ? this.closest(sel) : null;
            if (t) { t.remove(); }
        },
        'img.unveil': function () {
            var media = this.closest('.eb-skeleton, .eb-food-card-media') || this.parentElement;
            if (media) { media.classList.remove('eb-skeleton'); }
        },
        'img.error-placeholder': function () {
            var media = this.closest('.eb-food-card-media, .eb-skeleton') || this.parentElement;
            if (media) {
                media.classList.remove('eb-skeleton');
                media.classList.add('eb-food-card-placeholder');
            }
            this.remove();
        },
        'img.fallback': function () {
            this.onerror = null;
            if (this.parentElement) {
                this.parentElement.querySelectorAll('source').forEach(function (s) { s.remove(); });
            }
            this.removeAttribute('srcset');
            if (this.dataset.cspFallback) { this.src = this.dataset.cspFallback; }
        },
        'img.remove-gallery-item': function () {
            var item = this.closest('.gallery-item');
            if (item) { item.remove(); }
        },
        'checkout.mark-busy': function () {
            if (this.form && this.form.checkValidity && this.form.checkValidity()) {
                this.setAttribute('data-saving', '');
                this.setAttribute('aria-busy', 'true');
            }
        }
    };

    function argsFor(el) {
        var raw = el.dataset.cspArgs;
        if (!raw) { return []; }
        try {
            var parsed = JSON.parse(raw);
            return Array.isArray(parsed) ? parsed : [parsed];
        } catch (e) { return []; }
    }

    function resolve(name) {
        if (Object.prototype.hasOwnProperty.call(builtins, name)) { return builtins[name]; }
        if (typeof window[name] === 'function') { return window[name]; }
        var parts = name.split('.');
        var obj = window;
        for (var i = 0; i < parts.length - 1; i++) {
            obj = obj && obj[parts[i]];
        }
        return obj ? obj[parts[parts.length - 1]] : null;
    }

    function runAction(attr, el) {
        if (!el || !el.getAttribute) { return; }
        var name = el.getAttribute(attr);
        if (!name) { return; }
        var fn = resolve(name);
        if (typeof fn !== 'function') { return; }
        fn.apply(el, argsFor(el));
    }

    function dispatch(attr, ev) {
        var el = ev.target && ev.target.closest ? ev.target.closest('[' + attr + ']') : null;
        if (!el) { return; }
        runAction(attr, el);
    }

    // Stylesheets or images that finished loading (from preload, HTTP cache, or service worker)
    // before this script executed already fired their load/error event — sweep them explicitly.
    function sweepSettledResources() {
        document.querySelectorAll('link[data-csp-load]').forEach(function (link) {
            try {
                if (link.sheet) { runAction('data-csp-load', link); }
            } catch (e) {
                runAction('data-csp-load', link);
            }
        });
        document.querySelectorAll('img[data-csp-load], img[data-csp-error]').forEach(function (img) {
            if (!img.complete) { return; }
            if (img.naturalWidth > 0 && img.hasAttribute('data-csp-load')) {
                runAction('data-csp-load', img);
            } else if (
                img.naturalWidth === 0 &&
                img.hasAttribute('data-csp-error') &&
                !img.dataset.cspErrorHandled &&
                Boolean(img.currentSrc) &&
                img.offsetParent !== null &&
                (img.currentSrc || img.src || '').indexOf('.svg') === -1
            ) {
                img.dataset.cspErrorHandled = '1';
                runAction('data-csp-error', img);
            }
        });
    }

    ['click', 'change', 'input'].forEach(function (type) {
        document.addEventListener(type, function (ev) { dispatch('data-csp-' + type, ev); });
    });

    // submit handlers historically called event.preventDefault() themselves;
    // the delegated version always prevents the native submit first.
    document.addEventListener('submit', function (ev) {
        var el = ev.target;
        if (!el || !el.hasAttribute || !el.hasAttribute('data-csp-submit')) { return; }
        ev.preventDefault();
        var fn = resolve(el.getAttribute('data-csp-submit'));
        if (typeof fn === 'function') { fn.apply(el, argsFor(el)); }
    });

    // load/error do not bubble — capture phase catches them on any element.
    ['load', 'error'].forEach(function (type) {
        document.addEventListener(type, function (ev) {
            dispatch('data-csp-' + type, ev);
        }, true);
    });

    sweepSettledResources();
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', sweepSettledResources, { once: true });
    }
    window.addEventListener('load', sweepSettledResources, { once: true });
})();
