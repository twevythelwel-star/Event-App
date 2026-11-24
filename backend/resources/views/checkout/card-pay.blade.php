@extends('layouts.app')

@section('title', 'Pay for your order — EventBite')
@section('page-title', 'Secure card payment')

@push('head')
    <script src="https://js.stripe.com/v3/" defer></script>
@endpush

@section('content')
@php
    $balanceMinor = max(0, (int) $order->total_minor - (int) $order->amount_paid_minor);
    $currency = $order->currency;
@endphp
<div class="eb-checkout">
    <x-alert type="info" title="Secure payment">
        Card details go directly to Stripe — EventBite never sees or stores your card number.
        Apple Pay and Google Pay appear automatically in the payment form when your device supports them.
    </x-alert>

    <section class="eb-card eb-checkout-body" aria-labelledby="card-pay-heading">
        <h2 id="card-pay-heading" class="eb-text-section-title" style="margin: 0 0 var(--space-2);">
            Pay {{ \App\Support\Money::formatMinor($balanceMinor, $currency) }} for order {{ $order->order_number }}
        </h2>
        <p class="eb-text-supporting" style="margin: 0 0 var(--space-4);">
            {{ $event?->title ?? 'Your event' }} · {{ $order->customer_name }}
        </p>

        <div id="payment-element" role="region" aria-label="Card payment form" style="margin-bottom: var(--space-4);"></div>

        <p id="card-pay-error" class="eb-field-error" role="alert" hidden></p>
        <p id="card-pay-status" class="eb-help-text" role="status" aria-live="polite" hidden></p>

        <div class="eb-cluster" style="gap: var(--space-3);">
            <button type="button" id="pay-button" class="eb-btn eb-btn-primary" disabled>
                Pay {{ \App\Support\Money::formatMinor($balanceMinor, $currency) }}
            </button>
            <a href="{{ $returnUrl }}" class="eb-btn eb-btn-ghost">Back to order</a>
        </div>
        <p class="eb-help-text eb-mt-3">
            Your ticket QR code is issued as soon as Stripe confirms the payment — usually within seconds.
        </p>
    </section>
</div>

<script nonce="{{ $cspNonce ?? '' }}">
(function () {
    'use strict';
    var clientSecret = @json($clientSecret);
    var publishableKey = @json($publishableKey);
    var statusUrl = @json($statusUrl);
    var returnUrl = @json($returnUrl);
    var button = document.getElementById('pay-button');
    var errorBox = document.getElementById('card-pay-error');
    var statusBox = document.getElementById('card-pay-status');
    var pollTimer = null;

    function showError(message) {
        errorBox.hidden = false;
        errorBox.textContent = message;
    }
    function showStatus(message) {
        statusBox.hidden = false;
        statusBox.textContent = message;
    }

    function pollUntilPaid() {
        if (pollTimer) return;
        pollTimer = window.setInterval(function () {
            fetch(statusUrl, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (data && data.paid) {
                        window.clearInterval(pollTimer);
                        window.location.href = returnUrl;
                    }
                })
                .catch(function () {});
        }, 2500);
        // Give up polling after two minutes; the webhook still settles the order.
        window.setTimeout(function () { window.clearInterval(pollTimer); pollTimer = null; }, 120000);
    }

    function boot() {
        if (!window.Stripe || !publishableKey) {
            showError('Card payments are not available right now. Please try again later or choose another payment method.');
            return;
        }
        var stripe = Stripe(publishableKey);
        var elements = stripe.elements({ clientSecret: clientSecret });
        var paymentElement = elements.create('payment', {
            layout: 'tabs',
            paymentMethodOrder: ['card', 'apple_pay', 'google_pay', 'cashapp'],
        });
        paymentElement.mount('#payment-element');
        paymentElement.on('ready', function () { button.disabled = false; });
        paymentElement.on('loaderror', function (event) {
            showError((event.error && event.error.message) || 'The payment form could not be loaded.');
        });

        button.addEventListener('click', function () {
            button.disabled = true;
            errorBox.hidden = true;
            showStatus('Processing your payment…');
            stripe.confirmPayment({
                elements: elements,
                confirmParams: { return_url: returnUrl },
                redirect: 'if_required',
            }).then(function (result) {
                if (result.error) {
                    button.disabled = false;
                    statusBox.hidden = true;
                    showError(result.error.message || 'The payment could not be completed.');
                    return;
                }
                showStatus('Payment received — confirming your ticket…');
                pollUntilPaid();
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            var tries = 0;
            var timer = window.setInterval(function () {
                tries++;
                if (window.Stripe || tries > 100) {
                    window.clearInterval(timer);
                    boot();
                }
            }, 100);
        });
    } else {
        boot();
    }
})();
</script>
@endsection
