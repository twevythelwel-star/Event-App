@extends('layouts.app')

@section('title', 'Order food — ' . $event->title . ' — EventBite')
@section('page-title', 'Quick order')

@unless($closedReason)
@push('head')
    <script nonce="{{ $cspNonce ?? '' }}" src="https://js.stripe.com/v3/" defer></script>
@endpush
@endunless

@section('content')
<div class="eb-stack" style="gap: var(--space-4); max-width: 36rem; margin: 0 auto;">
    <x-page-header :title="'Order food' . ($table ? ' · Table ' . $table : '')" :badge="$event->title"
                   description="Pick your dishes and pay with Apple Pay, Google Pay or a card. We'll text you when it's ready." />

    @if($closedReason)
        <x-alert type="info">{{ $closedReason }}</x-alert>
    @elseif($menu->isEmpty())
        <x-empty-state title="Nothing on the menu right now" description="Check back soon or visit a food stand." />
    @else
        <form id="quick-order" class="eb-panel card eb-stack" style="padding: var(--space-4); gap: var(--space-3);"
              data-quote-url="{{ route('events.quick-order.quote', $event->id) }}"
              data-place-url="{{ route('events.quick-order.place', $event->id) }}"
              data-publishable-key="{{ $publishableKey }}"
              data-currency="{{ strtolower($event->currency ?: 'USD') }}"
              data-idempotency-key="{{ $idempotencyKey }}"
              data-table="{{ $table }}">
            <ul class="eb-stack" style="list-style: none; padding: 0; margin: 0; gap: var(--space-2);">
                @foreach($menu as $dish)
                    <li class="eb-cluster" style="justify-content: space-between;">
                        <label for="dish-{{ $dish['id'] }}" style="flex: 1;">
                            <strong>{{ $dish['name'] }}</strong>
                            <span class="eb-help-text">{{ \App\Support\Money::formatMinor($dish['price_minor'], $event->currency ?: 'USD') }}</span>
                        </label>
                        <input class="eb-input" style="width: 4.5rem;" type="number" min="0" max="20" value="0"
                               id="dish-{{ $dish['id'] }}" name="items[{{ $dish['id'] }}]" data-dish inputmode="numeric">
                    </li>
                @endforeach
            </ul>
            <p class="eb-cluster" style="justify-content: space-between; margin: 0;" aria-live="polite">
                <strong>Total</strong><strong id="quick-total">—</strong>
            </p>
            <p id="quick-problems" class="eb-field-error" role="alert" style="display: none;"></p>
            <div id="express-checkout" aria-label="Apple Pay or Google Pay"></div>
            <button type="button" id="pay-card" class="eb-btn eb-btn-secondary" disabled>Pay with card instead</button>
            <p class="eb-help-text eb-m-0">Your order is only confirmed once the payment goes through.</p>
        </form>
    @endif
</div>
@endsection

@unless($closedReason)
@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
window.addEventListener('load', function () {
    const form = document.getElementById('quick-order');
    if (!form || typeof Stripe === 'undefined') { return; }
    const totalEl = document.getElementById('quick-total');
    const problemsEl = document.getElementById('quick-problems');
    const cardButton = document.getElementById('pay-card');
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const stripe = Stripe(form.dataset.publishableKey);
    let amount = 0;
    let elements = null;
    let quoteTimer = null;

    function payload() {
        const items = {};
        form.querySelectorAll('[data-dish]').forEach(function (input) {
            const id = input.name.slice(6, -1);
            const quantity = parseInt(input.value, 10) || 0;
            if (quantity > 0) { items[id] = quantity; }
        });
        return { items: items, table: form.dataset.table || null, idempotency_key: form.dataset.idempotencyKey };
    }

    async function post(url, body) {
        const res = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify(body),
        });
        const data = await res.json().catch(function () { return {}; });
        if (!res.ok) { throw new Error(data.message || 'Something went wrong. Please try again.'); }
        return data;
    }

    function showProblem(text) {
        problemsEl.textContent = text || '';
        problemsEl.style.display = text ? 'block' : 'none';
    }

    async function requote() {
        const body = payload();
        if (Object.keys(body.items).length === 0) {
            amount = 0;
            totalEl.textContent = '—';
            cardButton.disabled = true;
            return;
        }
        try {
            const quote = await post(form.dataset.quoteUrl, body);
            amount = quote.total_minor;
            totalEl.textContent = new Intl.NumberFormat(undefined, { style: 'currency', currency: quote.currency.toUpperCase() }).format(amount / 100);
            showProblem(quote.problems.join(' '));
            cardButton.disabled = amount <= 0 || quote.problems.length > 0;
            mountExpress();
        } catch (e) {
            showProblem(e.message);
        }
    }

    function mountExpress() {
        if (amount <= 0) { return; }
        if (elements) { elements.update({ amount: amount }); return; }
        elements = stripe.elements({ mode: 'payment', amount: amount, currency: form.dataset.currency });
        const express = elements.create('expressCheckout', { buttonType: { applePay: 'buy', googlePay: 'buy' } });
        express.mount('#express-checkout');
        express.on('confirm', async function () {
            const submitted = await elements.submit();
            if (submitted.error) { showProblem(submitted.error.message); return; }
            try {
                const order = await post(form.dataset.placeUrl, payload());
                const result = await stripe.confirmPayment({
                    elements: elements,
                    clientSecret: order.client_secret,
                    confirmParams: { return_url: order.return_url },
                    redirect: 'if_required',
                });
                if (result.error) { showProblem(result.error.message); return; }
                window.location.href = order.return_url;
            } catch (e) {
                showProblem(e.message);
            }
        });
    }

    cardButton.addEventListener('click', async function () {
        cardButton.disabled = true;
        try {
            const order = await post(form.dataset.placeUrl, payload());
            window.location.href = order.card_url;
        } catch (e) {
            showProblem(e.message);
            cardButton.disabled = false;
        }
    });

    form.querySelectorAll('[data-dish]').forEach(function (input) {
        input.addEventListener('input', function () {
            clearTimeout(quoteTimer);
            quoteTimer = setTimeout(requote, 300);
        });
    });
});
</script>
@endpush
@endunless
