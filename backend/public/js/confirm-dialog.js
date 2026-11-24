/*
 * EventBite confirmation dialog.
 *
 * Replaces native window.confirm() with the shared .eb-modal dialog so every
 * destructive or consequential action gets the same accessible, on-brand
 * confirmation (focus trap, Escape/backdrop close, labelled buttons).
 *
 * Usage:
 *   <form data-confirm="Delete this item?" data-confirm-destructive> ... </form>
 *   <a href="..." data-confirm="Leave this page?"> ... </a>
 *   <button data-confirm="..." data-confirm-action="submit" data-confirm-form="form-id">
 *
 * Optional attributes: data-confirm-title, data-confirm-text (confirm label).
 * The server still validates every action — this is presentation only.
 */
(function () {
    'use strict';

    var FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
    var backdrop = null;
    var messageEl = null;
    var titleEl = null;
    var confirmBtn = null;
    var cancelBtn = null;
    var inputWrap = null;
    var inputEl = null;
    var inputLabelEl = null;
    var pending = null; // { type: 'submit'|'navigate'|'form'|'custom', el, confirmed, input }
    var pendingPromise = null;

    function build() {
        if (backdrop) { return; }
        backdrop = document.createElement('div');
        backdrop.className = 'eb-modal-backdrop';
        backdrop.setAttribute('role', 'dialog');
        backdrop.setAttribute('aria-modal', 'true');
        backdrop.setAttribute('aria-labelledby', 'eb-confirm-title');
        backdrop.setAttribute('aria-describedby', 'eb-confirm-message');
        backdrop.style.display = 'none';
        backdrop.innerHTML =
            '<div class="eb-modal" style="max-width: 26rem;">' +
                '<div class="eb-modal-head">' +
                    '<h2 id="eb-confirm-title" class="eb-h3" style="margin: 0;">Please confirm</h2>' +
                    '<button type="button" class="eb-modal-close" data-eb-confirm-cancel aria-label="Close">✕</button>' +
                '</div>' +
                '<p id="eb-confirm-message" class="eb-text-body" style="margin: 0 0 var(--space-4);"></p>' +
                '<div data-eb-confirm-input-wrap hidden style="margin-bottom: var(--space-4);">' +
                    '<label class="eb-label" for="eb-confirm-input" data-eb-confirm-input-label>Details</label>' +
                    '<textarea id="eb-confirm-input" class="eb-input" rows="3" maxlength="500"></textarea>' +
                '</div>' +
                '<div style="display: flex; justify-content: flex-end; gap: var(--space-3); flex-wrap: wrap;">' +
                    '<button type="button" class="eb-btn eb-btn-secondary" data-eb-confirm-cancel>Cancel</button>' +
                    '<button type="button" class="eb-btn eb-btn-primary" data-eb-confirm-ok data-prevent-double-submit="true">Confirm</button>' +
                '</div>' +
            '</div>';
        document.body.appendChild(backdrop);
        titleEl = backdrop.querySelector('#eb-confirm-title');
        messageEl = backdrop.querySelector('#eb-confirm-message');
        confirmBtn = backdrop.querySelector('[data-eb-confirm-ok]');
        cancelBtn = backdrop.querySelector('[data-eb-confirm-cancel]');
        inputWrap = backdrop.querySelector('[data-eb-confirm-input-wrap]');
        inputEl = backdrop.querySelector('#eb-confirm-input');
        inputLabelEl = backdrop.querySelector('[data-eb-confirm-input-label]');

        backdrop.addEventListener('click', function (event) {
            if (event.target === backdrop || event.target.closest('[data-eb-confirm-cancel]')) { close(); }
        });
        document.addEventListener('keydown', function (event) {
            if (backdrop.style.display === 'none') { return; }
            if (event.key === 'Escape') { event.preventDefault(); close(); return; }
            if (event.key === 'Tab') {
                var items = Array.prototype.slice.call(backdrop.querySelectorAll(FOCUSABLE));
                if (!items.length) { return; }
                var first = items[0], last = items[items.length - 1];
                if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
                else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
            }
        });
        confirmBtn.addEventListener('click', function () {
            var action = pending;
            var input = inputWrap && !inputWrap.hidden ? inputEl.value : null;
            close();
            if (pendingPromise) {
                var resolve = pendingPromise;
                pendingPromise = null;
                resolve(input === null ? true : input);
                return;
            }
            if (!action) { return; }
            if (action.type === 'submit' && action.el) {
                action.el.dataset.ebConfirmed = '1';
                if (action.el.requestSubmit) { action.el.requestSubmit(); } else { action.el.submit(); }
            } else if (action.type === 'custom' && action.el) {
                action.el.dispatchEvent(new CustomEvent('eb:confirmed', { bubbles: true }));
            } else if (action.type === 'navigate' && action.url) {
                window.location.assign(action.url);
            } else if (action.type === 'form' && action.el) {
                var form = document.getElementById(action.el);
                if (form) {
                    if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); }
                }
            }
        });
    }

    function open(message, title, confirmLabel, destructive, action, input) {
        build();
        titleEl.textContent = title || 'Please confirm';
        messageEl.textContent = message;
        confirmBtn.textContent = confirmLabel || 'Confirm';
        confirmBtn.className = 'eb-btn ' + (destructive ? 'eb-btn-destructive' : 'eb-btn-primary');
        if (input) {
            inputWrap.hidden = false;
            inputLabelEl.textContent = input.label || 'Details';
            inputEl.value = '';
            inputEl.required = !!input.required;
            inputEl.placeholder = input.placeholder || '';
        } else {
            inputWrap.hidden = true;
            inputEl.required = false;
        }
        pending = action;
        backdrop.style.display = 'flex';
        document.body.style.overflow = 'hidden';
        (input ? inputEl : confirmBtn).focus();
    }

    function close() {
        if (!backdrop) { return; }
        backdrop.style.display = 'none';
        document.body.style.overflow = '';
        pending = null;
        if (pendingPromise) {
            var resolve = pendingPromise;
            pendingPromise = null;
            resolve(null);
        }
    }

    /*
     * Promise API for flows that need a decision (and optionally a text answer)
     * before running custom logic — e.g. payment verify/reject on the dashboards.
     *   EventBiteConfirm.ask({ message, title, confirmText, destructive,
     *                          input: { label, required, placeholder } })
     * resolves to: true (confirmed, no input) | string (input value) | null (cancelled).
     */
    window.EventBiteConfirm = {
        ask: function (options) {
            options = options || {};
            build();
            return new Promise(function (resolve) {
                pendingPromise = resolve;
                open(options.message || '', options.title || '', options.confirmText || '',
                    !!options.destructive, null, options.input || null);
            });
        }
    };

    function attrs(el) {
        return {
            message: el.getAttribute('data-confirm') || '',
            title: el.getAttribute('data-confirm-title') || '',
            text: el.getAttribute('data-confirm-text') || '',
            destructive: el.hasAttribute('data-confirm-destructive') || el.hasAttribute('data-confirm-danger')
        };
    }

    // Forms: <form data-confirm="...">
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || form.dataset.ebConfirmed === '1') { return; }
        var message = form.getAttribute('data-confirm');
        if (!message) { return; }
        var a = attrs(form);
        event.preventDefault();
        open(a.message, a.title, a.text, a.destructive, { type: 'submit', el: form });
    }, true);

    // Links and buttons that navigate: <a data-confirm="..." href="...">
    document.addEventListener('click', function (event) {
        var el = event.target.closest('[data-confirm]');
        if (!el || el.dataset.ebConfirmed === '1') { return; }
        if (el instanceof HTMLFormElement) { return; } // handled by submit listener
        var message = el.getAttribute('data-confirm');
        if (!message) { return; }
        // Buttons that submit a form are normally handled by the submit listener.
        // Exception: the confirm message lives on the button while the form has none —
        // intercept here and submit the associated form after confirmation.
        if (el.tagName === 'BUTTON' && (el.type === 'submit' || !el.type)) {
            var form = el.form || (el.getAttribute('form') ? document.getElementById(el.getAttribute('form')) : null);
            if (form && !form.dataset.ebConfirmed && !form.hasAttribute('data-confirm')) {
                var a2 = attrs(el);
                event.preventDefault();
                open(a2.message, a2.title, a2.text, a2.destructive, { type: 'form', el: form.id });
                return;
            }
            if (form && !form.dataset.ebConfirmed) { return; }
        }
        var a = attrs(el);
        event.preventDefault();
        var url = el.getAttribute('href') || el.getAttribute('data-confirm-href') || null;
        var targetForm = el.getAttribute('data-confirm-form') || null;
        var action = url ? { type: 'navigate', url: url }
            : targetForm ? { type: 'form', el: targetForm }
            : { type: 'custom', el: el }; // arbitrary element: fires eb:confirmed on confirm
        open(a.message, a.title, a.text, a.destructive, action);
    }, true);
})();
