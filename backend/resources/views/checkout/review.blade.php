@extends('layouts.app')

@section('title', 'Checkout — ' . $event->title)
@section('page-title', 'Checkout')

@section('content')
@php
    $currency = $quote['currency'];
    $lines = collect($quote['lines'])->map(fn ($line) => [
        'label' => $line['quantity'] . ' × ' . $line['label'] . ($line['detail'] ? ' (' . $line['detail'] . ')' : ''),
        'amount_minor' => $line['line_total_minor'],
    ])->all();
    $totals = $quote['totals'];
    $selectedMethod = old('method', count($methods) === 1 ? $methods[0]['value'] : null);
    // Transfer reference fields only apply to manual methods (Zelle, Cash App, bank) — never card or cash.
    $manualValues = collect($methods)
        ->filter(fn ($m) => \App\Payments\PaymentMethods::kind($m['value']) === \App\Payments\PaymentMethods::MANUAL)
        ->pluck('value');
@endphp
<div class="eb-checkout">
    @include('checkout._event-header')
    @include('checkout._steps', ['current' => 'Checkout'])

    @if($quote['problems'] !== [])
        <x-alert type="warning" title="Please update your order">
            <ul style="margin: 4px 0 0; padding-left: 18px;">
                @foreach($quote['problems'] as $problem)<li>{{ $problem }}</li>@endforeach
            </ul>
            <a href="{{ route($backRoute, $event) }}" style="color: inherit; font-weight: 700;">Change your order</a>
        </x-alert>
    @endif

    <section class="eb-card eb-checkout-body" aria-labelledby="summary-heading">
        <h2 id="summary-heading" class="eb-text-section-title" style="margin: 0 0 var(--space-3);">Your order</h2>
        @if($quote['empty'])
            <x-empty-state icon="tickets" illustration="orders" title="Nothing in your order" description="Choose tickets or food to continue."
                :action-href="route($backRoute, $event)" action-label="Choose items" />
        @else
            <x-price-summary :lines="$lines" :charges="$totals->charges" :subtotal-minor="$totals->subtotalMinor"
                :total-minor="$totals->totalMinor()" :currency="$currency" :show-graphic="true"
                note="This is the full price you will pay. Prices come from the organizer and are checked again when you place the order." />
            <a href="{{ route($backRoute, $event) }}" class="eb-text-label" style="display: inline-block; margin-top: var(--space-3);">Change order</a>

            {{-- Discount code: checked when applied, and again when the order is placed. --}}
            <div class="eb-discount-code">
                @if($quote['discount_code'] ?? null)
                    <form method="POST" action="{{ route('checkout.code.remove', $event) }}" class="eb-cluster">
                        @csrf @method('DELETE')
                        <span>Code <strong>{{ $quote['discount_code'] }}</strong> applied.</span>
                        <button type="submit" class="eb-btn eb-btn-ghost eb-btn-sm">Remove</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('checkout.code.apply', $event) }}" class="eb-cluster" style="align-items: flex-end;">
                        @csrf
                        <div class="eb-form-group" style="flex: 1 1 200px; margin: 0;">
                            <label class="eb-label" for="discount-code">Discount code</label>
                            <input class="eb-input" id="discount-code" name="discount_code" maxlength="40" autocomplete="off" value="{{ old('discount_code') }}"
                                   @error('discount_code') aria-invalid="true" aria-describedby="discount-code-error" @enderror>
                        </div>
                        <button type="submit" class="eb-btn eb-btn-secondary">Apply</button>
                    </form>
                    @error('discount_code')<div class="eb-field-error" id="discount-code-error" role="alert"><span>{{ $message }}</span></div>@enderror
                @endif
            </div>
            @if(!empty($holds))
                <p class="eb-help-text" style="margin: var(--space-2) 0 0;">Your tickets are held until {{ collect($holds)->min('expires_at')?->copy()->setTimezone($event->timezone ?: config('app.timezone'))->format('g:i A') }}.</p>
            @endif
        @endif
    </section>

    @unless($quote['empty'])
        <form method="POST" action="{{ route('checkout.place', $event) }}" class="eb-card eb-checkout-body" novalidate>
            @csrf
            <input type="hidden" name="quoted_total_minor" value="{{ $totals->totalMinor() }}">

            <h2 class="eb-text-section-title" style="margin: 0 0 var(--space-3);">Your details</h2>
            <x-form-field name="customer_name" label="Name for the order"
                :value="old('customer_name', auth()->user()->name)" :required="true" autocomplete="name"
                help="Shown to staff when you collect food or check in." :error="$errors->first('customer_name')" />
            <p class="eb-help-text" style="margin: 0 0 var(--space-3);">Order updates and your receipt are emailed to {{ auth()->user()->email }}, the email on your account.</p>
            <x-form-field name="customer_phone" type="tel" label="Phone or WhatsApp"
                :value="old('customer_phone', auth()->user()->phone)" :required="true" placeholder="+1 305 555 0142"
                help="We text order and payment updates here." :error="$errors->first('customer_phone')" />

            <fieldset style="border: 0; padding: 0; margin: var(--space-5) 0 0;" aria-describedby="method-help">
                <legend class="eb-text-section-title eb-mb-3">Payment method</legend>
                @if($methods === [])
                    <x-alert type="error">The organizer hasn't set up a way to pay yet, so orders can't be placed. Please check back later.</x-alert>
                @else
                    <div class="eb-stack" style="gap: var(--space-2);">
                        @foreach($methods as $method)
                            <x-payment-method :value="$method['value']" :label="$method['label']" :description="$method['description']"
                                :icon="$method['icon']" :checked="$selectedMethod === $method['value']" required />
                        @endforeach
                    </div>
                    {{-- Transfer instructions appear as soon as a method with them is picked, so there are no surprises after ordering. --}}
                    @foreach($methods as $method)
                        @if(!empty($method['instructions']))
                            <div class="eb-mt-3" data-pay-instructions="{{ $method['value'] }}" @if($selectedMethod !== $method['value']) hidden @endif>
                                <p class="eb-text-label" style="margin: 0 0 4px;">{{ $method['label'] }} — what to do</p>
                                <div class="eb-checkout-instructions">{!! nl2br(e($method['instructions'])) !!}</div>
                            </div>
                        @endif
                    @endforeach
                    <p id="method-help" class="eb-help-text" style="margin: var(--space-2) 0 0;">Your ticket shows Pending until the organizer confirms your payment.</p>
                    @error('method')<p class="eb-field-error" role="alert">{{ $message }}</p>@enderror
                @endif
            </fieldset>

            @if($manualValues->isNotEmpty())
                <details class="eb-checkout-details" data-pay-reference="{{ $manualValues->implode(',') }}"
                         @if($selectedMethod === null || ! $manualValues->contains($selectedMethod)) hidden @endif
                         @if(old('payment_reference')) open @endif>
                    <summary>Already sent a transfer? Add the reference</summary>
                    <div class="eb-stack" style="gap: var(--space-3); margin-top: var(--space-3);">
                        <x-form-field name="payment_reference" label="Transfer reference (optional)" :value="old('payment_reference')"
                            placeholder="e.g. NCB-109284" :error="$errors->first('payment_reference')" />
                        <x-form-field name="sender_name" label="Name on the paying account (optional)" :value="old('sender_name')"
                            :error="$errors->first('sender_name')" />
                    </div>
                </details>
            @endif

            <div class="eb-checkout-bar">
                <span><span class="eb-text-label" style="display: block;">Total</span><span class="eb-text-price">{{ \App\Support\Money::formatMinor($totals->totalMinor(), $currency) }}</span></span>
                <button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true"
                        data-track="checkout_step" data-step="place"
                        @disabled($methods === [] || $quote['problems'] !== [])>Place order</button>
            </div>
        </form>
    @endunless
</div>

@once
<script nonce="{{ $cspNonce ?? '' }}">
    document.addEventListener('change', function (e) {
        if (!e.target.matches('input[type="radio"][name="method"]')) { return; }
        document.querySelectorAll('[data-pay-instructions]').forEach(function (el) {
            el.hidden = el.dataset.payInstructions !== e.target.value;
        });
        document.querySelectorAll('[data-pay-reference]').forEach(function (el) {
            el.hidden = !el.dataset.payReference.split(',').includes(e.target.value);
        });
    });
</script>
@endonce
@endsection
