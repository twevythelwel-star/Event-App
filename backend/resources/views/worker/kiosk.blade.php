@extends('layouts.app')

@section('title', 'Self check-in — ' . $event->title)
@section('page-title', 'Self check-in kiosk')

@section('content')
<div id="kiosk" class="eb-stack" style="gap: var(--space-5); max-width: 44rem; margin: 0 auto; text-align: center;"
     data-scan-url="{{ route('worker.scan', $event) }}"
     data-badge-url="{{ route('worker.kiosk.badge', [$event, '__ORDER__']) }}">
    <header>
        <p class="eb-help-text eb-m-0">{{ $event->title }}</p>
        <h1 style="font-size: clamp(1.8rem, 5vw, 3rem); margin: var(--space-2) 0;">Welcome! Scan your ticket</h1>
        <p class="eb-help-text">Hold the QR code from your ticket or phone up to the scanner.</p>
    </header>

    <form id="kiosk-form" class="eb-stack" style="gap: var(--space-3);" autocomplete="off">
        <label class="eb-sr-only" for="kiosk-code">Ticket QR code</label>
        <input id="kiosk-code" class="eb-input" style="font-size: 1.4rem; text-align: center; padding: var(--space-4);"
               name="ticket_code" maxlength="80" required autofocus inputmode="none" placeholder="Waiting for a scan…">
        <button type="submit" class="eb-btn eb-btn-primary">Check in</button>
    </form>

    <div id="kiosk-result" role="status" aria-live="assertive" class="eb-panel card" style="padding: var(--space-5); min-height: 9rem; display: none;">
        <p id="kiosk-headline" style="font-size: clamp(1.6rem, 4vw, 2.4rem); font-weight: 800; margin: 0;"></p>
        <p id="kiosk-detail" class="eb-help-text" style="font-size: 1.1rem;"></p>
        <a id="kiosk-badge" class="eb-btn eb-btn-secondary" target="_blank" rel="noopener" style="display: none;">Print my badge</a>
    </div>

    <div class="eb-cluster" style="justify-content: center; gap: var(--space-3);">
        <button type="button" id="kiosk-fullscreen" class="eb-btn eb-btn-ghost eb-btn-sm">Full screen</button>
        <label class="eb-cluster eb-help-text" style="gap: var(--space-1);"><input type="checkbox" id="kiosk-autoprint" checked> Print badge automatically</label>
        <a class="eb-btn eb-btn-ghost eb-btn-sm" href="{{ route('worker.terminal', $event) }}">Exit kiosk</a>
    </div>
</div>
@endsection

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
(function () {
    const root = document.getElementById('kiosk');
    const form = document.getElementById('kiosk-form');
    const input = document.getElementById('kiosk-code');
    const box = document.getElementById('kiosk-result');
    const headline = document.getElementById('kiosk-headline');
    const detail = document.getElementById('kiosk-detail');
    const badgeLink = document.getElementById('kiosk-badge');
    const autoPrint = document.getElementById('kiosk-autoprint');
    const RESET_AFTER_MS = 8000;
    let resetTimer = null;
    let busy = false;

    function uuid() {
        return window.crypto && crypto.randomUUID ? crypto.randomUUID() : null;
    }

    function show(ok, title, text, orderNumber) {
        box.style.display = 'block';
        box.style.borderLeft = '8px solid ' + (ok ? 'var(--color-success, #16a34a)' : 'var(--color-danger, #dc2626)');
        headline.textContent = title;
        detail.textContent = text || '';
        if (ok && orderNumber) {
            badgeLink.href = root.dataset.badgeUrl.replace('__ORDER__', encodeURIComponent(orderNumber));
            badgeLink.style.display = 'inline-flex';
            if (autoPrint.checked) {
                window.open(badgeLink.href, '_blank', 'noopener');
            }
        } else {
            badgeLink.style.display = 'none';
        }
        clearTimeout(resetTimer);
        resetTimer = setTimeout(reset, RESET_AFTER_MS);
    }

    function reset() {
        box.style.display = 'none';
        input.value = '';
        input.focus();
    }

    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        const code = input.value.trim();
        if (!code || busy) { return; }
        busy = true;
        input.value = '';
        try {
            const body = { ticket_code: code };
            const requestId = uuid();
            if (requestId) { body.scan_request_id = requestId; }
            const res = await fetch(root.dataset.scanUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify(body),
            });
            const data = await res.json().catch(function () { return {}; });
            const ticket = data.ticket || {};
            const firstName = (ticket.customer_name || ticket.holder_name || '').split(' ')[0];
            if (data.valid && !data.already_admitted) {
                show(true, firstName ? 'Welcome, ' + firstName + '!' : 'Welcome!', 'You\'re checked in. Enjoy the event.', ticket.order_number);
            } else if (data.already_admitted) {
                show(false, 'Already checked in', 'This ticket was already used. Please see a staff member.', null);
            } else {
                show(false, 'We couldn\'t check you in', 'Please see a staff member at the desk.', null);
            }
        } catch (err) {
            show(false, 'Connection problem', 'Please see a staff member at the desk.', null);
        } finally {
            busy = false;
            input.focus();
        }
    });

    document.getElementById('kiosk-fullscreen').addEventListener('click', function () {
        if (document.documentElement.requestFullscreen) { document.documentElement.requestFullscreen(); }
        input.focus();
    });
    // Keep the scanner's keystrokes landing in the field.
    document.addEventListener('click', function (e) {
        if (!e.target.closest('a, button, input, label')) { input.focus(); }
    });
})();
</script>
@endpush
