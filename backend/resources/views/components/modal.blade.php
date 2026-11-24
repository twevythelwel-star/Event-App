{{--
    Dialog shell. Content goes in the slot. Open it with any element carrying
    data-modal-open="{id}"; close with the ✕ button, Escape, or data-modal-close.
    Props: id, title, open (start open, e.g. to show validation errors after a failed submit).
    A dialog is presentation only: anything it confirms is still checked on the server.
--}}
@props([
    'id',
    'title',
    'open' => false,
])

<div id="{{ $id }}" class="eb-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="{{ $id }}-title"
     data-modal @unless($open) style="display: none;" @endunless>
    <div {{ $attributes->merge(['class' => 'eb-modal']) }}>
        <div class="eb-modal-head">
            <h2 id="{{ $id }}-title" class="eb-h3 eb-m-0">{{ $title }}</h2>
            <button type="button" class="eb-modal-close" data-modal-close aria-label="Close">✕</button>
        </div>
        {{ $slot }}
    </div>
</div>

@once
    <script nonce="{{ $cspNonce ?? '' }}">
        (function () {
            var lastTrigger = null;
            var FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
            function focusables(modal) {
                return Array.prototype.slice.call(modal.querySelectorAll(FOCUSABLE));
            }
            function topLevel(el) {
                while (el.parentElement && el.parentElement !== document.body) { el = el.parentElement; }
                return el;
            }
            function setBackgroundInert(modal, inert) {
                var root = topLevel(modal);
                Array.prototype.forEach.call(document.body.children, function (el) {
                    if (el === root) { return; }
                    if (inert) {
                        if (!el.hasAttribute('data-modal-inerted')) {
                            el.setAttribute('data-modal-inerted', '');
                            el.setAttribute('inert', '');
                            if (!el.hasAttribute('aria-hidden')) {
                                el.setAttribute('aria-hidden', 'true');
                                el.setAttribute('data-modal-aria-hidden', '');
                            }
                        }
                    } else if (el.hasAttribute('data-modal-inerted')) {
                        el.removeAttribute('data-modal-inerted');
                        el.removeAttribute('inert');
                        if (el.hasAttribute('data-modal-aria-hidden')) {
                            el.removeAttribute('aria-hidden');
                            el.removeAttribute('data-modal-aria-hidden');
                        }
                    }
                });
            }
            function trapTab(e, modal) {
                var items = focusables(modal);
                if (!items.length) { e.preventDefault(); return; }
                var first = items[0];
                var last = items[items.length - 1];
                if (e.shiftKey && document.activeElement === first) {
                    last.focus(); e.preventDefault();
                } else if (!e.shiftKey && document.activeElement === last) {
                    first.focus(); e.preventDefault();
                }
            }
            function show(modal, trigger) {
                lastTrigger = trigger || null;
                modal.style.display = '';
                setBackgroundInert(modal, true);
                var focusable = modal.querySelector('input, select, textarea, button:not([data-modal-close]), a[href]');
                (focusable || modal.querySelector('[data-modal-close]')).focus();
            }
            function hide(modal) {
                modal.style.display = 'none';
                setBackgroundInert(modal, false);
                if (lastTrigger) { lastTrigger.focus(); }
            }
            document.addEventListener('click', function (e) {
                var opener = e.target.closest('[data-modal-open]');
                if (opener) {
                    var modal = document.getElementById(opener.dataset.modalOpen);
                    if (modal) { e.preventDefault(); show(modal, opener); }
                    return;
                }
                var closer = e.target.closest('[data-modal-close]');
                if (closer) { hide(closer.closest('[data-modal]')); return; }
                if (e.target.matches('[data-modal]')) { hide(e.target); }
            });
            document.addEventListener('keydown', function (e) {
                var open = Array.prototype.filter.call(document.querySelectorAll('[data-modal]'), function (m) {
                    return m.style.display !== 'none';
                });
                if (!open.length) { return; }
                var modal = open[open.length - 1];
                if (e.key === 'Tab') { trapTab(e, modal); return; }
                if (e.key === 'Escape') { hide(modal); }
            });
        })();
    </script>
@endonce
