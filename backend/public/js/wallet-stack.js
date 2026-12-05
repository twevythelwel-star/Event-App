/*
 * EventBite WalletStack (SwiftPieces WalletStack-inspired interactive pass deck).
 * Progressive enhancement: passes render readable semantic markup out of the box;
 * in Stack mode, tapping/activating any pass header unfolds it with spring easing,
 * tucks sibling passes into peeking strips, supports swipe-down-to-tuck, keyboard
 * ArrowUp/ArrowDown/Home/End/Escape navigation, and a Stack <-> Grid layout switcher.
 */
(function () {
    'use strict';

    function hapticTap() {
        try {
            if (navigator && typeof navigator.vibrate === 'function') {
                navigator.vibrate(8);
            }
        } catch (e) {
            /* ignore unsupported devices */
        }
    }

    function syncStackState(stack) {
        var isGrid = stack.getAttribute('data-layout') === 'grid';
        var passes = Array.prototype.slice.call(stack.querySelectorAll('[data-wallet-pass]'));
        var anyExpanded = false;

        passes.forEach(function (pass, idx) {
            pass.style.setProperty('--stack-index', String(idx));
            var trigger = pass.querySelector('[data-wallet-pass-toggle]');
            var expanded = isGrid || pass.classList.contains('is-expanded');
            if (expanded) {
                anyExpanded = true;
            }
            if (trigger) {
                trigger.setAttribute('aria-expanded', expanded ? 'true' : 'false');
            }
        });

        stack.setAttribute('data-all-tucked', !isGrid && !anyExpanded ? 'true' : 'false');

        var hintText = stack.querySelector('[data-wallet-hint-text]');
        if (hintText) {
            hintText.textContent = isGrid
                ? 'Showing all passes side by side'
                : (anyExpanded ? 'Tap another pass header to switch, or tap again to tuck' : 'All passes tucked · Tap any pass to unfold');
        }
    }

    function initWalletStack(stack) {
        if (stack.dataset.walletReady === '1') {
            return;
        }
        stack.dataset.walletReady = '1';

        var passes = function () {
            return Array.prototype.slice.call(stack.querySelectorAll('[data-wallet-pass]'));
        };

        var triggers = function () {
            return Array.prototype.slice.call(stack.querySelectorAll('[data-wallet-pass-toggle]'));
        };

        function togglePass(targetPass) {
            if (stack.getAttribute('data-layout') === 'grid') {
                return;
            }
            var wasExpanded = targetPass.classList.contains('is-expanded');
            passes().forEach(function (pass) {
                pass.classList.toggle('is-expanded', !wasExpanded && pass === targetPass);
            });
            hapticTap();
            syncStackState(stack);
        }

        stack.addEventListener('click', function (event) {
            var layoutBtn = event.target.closest('[data-wallet-layout-btn]');
            if (layoutBtn && stack.contains(layoutBtn)) {
                var nextLayout = layoutBtn.getAttribute('data-wallet-layout-btn') === 'grid' ? 'grid' : 'stack';
                stack.setAttribute('data-layout', nextLayout);
                stack.querySelectorAll('[data-wallet-layout-btn]').forEach(function (btn) {
                    var active = btn === layoutBtn;
                    btn.classList.toggle('is-active', active);
                    btn.setAttribute('aria-pressed', active ? 'true' : 'false');
                });
                if (nextLayout === 'stack' && !stack.querySelector('[data-wallet-pass].is-expanded')) {
                    var first = passes()[0];
                    if (first) {
                        first.classList.add('is-expanded');
                    }
                }
                hapticTap();
                syncStackState(stack);
                return;
            }

            var trigger = event.target.closest('[data-wallet-pass-toggle]');
            if (trigger && stack.contains(trigger)) {
                var pass = trigger.closest('[data-wallet-pass]');
                if (pass) {
                    togglePass(pass);
                }
            }
        });

        // Keyboard navigation: ArrowUp / ArrowDown / Home / End between pass headers; Escape tucks active pass.
        stack.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && stack.getAttribute('data-layout') !== 'grid') {
                var openPass = event.target.closest('[data-wallet-pass].is-expanded');
                if (openPass && stack.contains(openPass)) {
                    event.preventDefault();
                    openPass.classList.remove('is-expanded');
                    syncStackState(stack);
                    var ownTrigger = openPass.querySelector('[data-wallet-pass-toggle]');
                    if (ownTrigger) {
                        ownTrigger.focus();
                    }
                    return;
                }
            }

            var activeTrigger = event.target.closest('[data-wallet-pass-toggle]');
            if (!activeTrigger || !stack.contains(activeTrigger)) {
                return;
            }
            var list = triggers();
            var idx = list.indexOf(activeTrigger);
            if (idx < 0) {
                return;
            }
            var nextIdx = -1;
            if (event.key === 'ArrowDown') {
                nextIdx = (idx + 1) % list.length;
            } else if (event.key === 'ArrowUp') {
                nextIdx = (idx - 1 + list.length) % list.length;
            } else if (event.key === 'Home') {
                nextIdx = 0;
            } else if (event.key === 'End') {
                nextIdx = list.length - 1;
            }
            if (nextIdx >= 0 && list[nextIdx]) {
                event.preventDefault();
                list[nextIdx].focus();
            }
        });

        // Touch / pointer swipe-down gesture on an expanded pass header to tuck it back into the stack.
        var dragStart = null;
        stack.addEventListener('pointerdown', function (event) {
            var trigger = event.target.closest('[data-wallet-pass-toggle]');
            var pass = trigger && trigger.closest('[data-wallet-pass].is-expanded');
            if (!pass || stack.getAttribute('data-layout') === 'grid') {
                dragStart = null;
                return;
            }
            dragStart = { x: event.clientX, y: event.clientY, pass: pass };
        });

        stack.addEventListener('pointerup', function (event) {
            if (!dragStart) {
                return;
            }
            var dy = event.clientY - dragStart.y;
            var dx = Math.abs(event.clientX - dragStart.x);
            var targetPass = dragStart.pass;
            dragStart = null;
            if (dy > 48 && dx < 40 && targetPass.classList.contains('is-expanded')) {
                targetPass.classList.remove('is-expanded');
                hapticTap();
                syncStackState(stack);
            }
        });

        syncStackState(stack);
    }

    function bootAll() {
        document.querySelectorAll('[data-wallet-stack]').forEach(initWalletStack);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootAll);
    } else {
        bootAll();
    }
})();
