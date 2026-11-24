@extends('layouts.app')

@section('title', 'Guest checkout — ' . $event->title)
@section('page-title', 'Guest checkout')

@section('content')
@php
    $currency = $event->currency ?: 'USD';
    $money = fn (int $minor) => \App\Support\Money::formatMinor($minor, $currency);
    $hasTickets = collect($tiers)->isNotEmpty();
    $hasFood = $food->isNotEmpty();
    $windows = collect($windows);
    $details = old() ? null : $guest;
    $selectedMethod = old('method', $details['method'] ?? (count($methods) === 1 ? $methods[0]['value'] : null));
    // Transfer reference fields only apply to manual methods (Zelle, Cash App, bank) — never card or cash.
    $manualValues = collect($methods)
        ->filter(fn ($m) => \App\Payments\PaymentMethods::kind($m['value']) === \App\Payments\PaymentMethods::MANUAL)
        ->pluck('value');
@endphp
<div class="eb-checkout">
    @include('checkout._event-header')
    @include('checkout._steps', ['current' => $steps[0]['label'] ?? 'Tickets'])

    <x-alert type="info" title="Checking out as a guest">
        No account needed. We'll email your order confirmation and a private link to track your order and show your ticket.
        Already have an account? <a href="{{ route('login') }}" style="color: inherit; font-weight: 700;">Sign in</a> for the full checkout.
    </x-alert>

    <form method="POST" action="{{ route('guest.checkout.save', $event) }}" class="eb-card eb-checkout-body" novalidate>
        @csrf

        @if($hasTickets)
            <fieldset style="border: 0; padding: 0; margin: 0 0 var(--space-5);">
                <legend class="eb-text-section-title eb-mb-3">Tickets</legend>
                <div class="eb-stack" style="gap: var(--space-3);">
                    @foreach($tiers as $tier)
                        <div class="eb-cluster" style="justify-content: space-between; gap: var(--space-3); flex-wrap: wrap;">
                            <div style="min-width: 0;">
                                <strong>{{ $tier['name'] }}</strong>
                                @if($tier['description'])<div class="eb-help-text">{{ \Illuminate\Support\Str::limit($tier['description'], 120) }}</div>@endif
                                <div class="eb-help-text">
                                    {{ $money($tier['price_minor']) }} each
                                    @if(!$tier['on_sale']) · {{ $tier['sale_window'] === 'ended' ? 'Sales ended' : 'Not on sale yet' }}
                                    @elseif($tier['available'] !== null) · {{ $tier['available'] }} left @endif
                                </div>
                            </div>
                            <div class="eb-form-group" style="margin: 0; width: 110px;">
                                <label class="eb-label" for="tier-{{ $tier['id'] }}">Qty</label>
                                <input class="eb-input" id="tier-{{ $tier['id'] }}" name="tiers[{{ $tier['id'] }}]" type="number"
                                       min="0" max="{{ max(0, (int) $tier['max']) }}" value="{{ old('tiers.' . $tier['id'], $cart['tiers'][$tier['id']] ?? 0) }}"
                                       @disabled(!$tier['on_sale'])>
                            </div>
                        </div>
                    @endforeach
                </div>
            </fieldset>
        @endif

        @if($hasFood)
            <fieldset style="border: 0; padding: 0; margin: 0 0 var(--space-5);">
                <legend class="eb-text-section-title" style="margin-bottom: var(--space-2);">Food &amp; drinks</legend>
                <p class="eb-help-text" style="margin: 0 0 var(--space-3);">Simple items only — dishes with custom choices are available after you <a href="{{ route('register') }}">create a free account</a>.</p>
                <div class="eb-stack" style="gap: var(--space-3);">
                    @foreach($food as $item)
                        <div class="eb-cluster" style="justify-content: space-between; gap: var(--space-3); flex-wrap: wrap;">
                            <div style="min-width: 0;">
                                <strong>{{ $item['name'] }}</strong>
                                <div class="eb-help-text">
                                    {{ $money($item['price_minor']) }} each
                                    @if($item['available_stock'] !== null) · {{ $item['available_stock'] }} left @endif
                                    @if($item['max_per_order'] > 0) · max {{ $item['max_per_order'] }} @endif
                                </div>
                            </div>
                            <div class="eb-form-group" style="margin: 0; width: 110px;">
                                <label class="eb-label" for="item-{{ $item['id'] }}">Qty</label>
                                <input class="eb-input" id="item-{{ $item['id'] }}" name="items[{{ $item['id'] }}]" type="number"
                                       min="0" max="20" value="{{ old('items.' . $item['id'], $cart['items'][$item['id']]['quantity'] ?? 0) }}">
                            </div>
                        </div>
                    @endforeach
                </div>

                <div class="eb-stack" style="gap: var(--space-3); margin-top: var(--space-4);">
                    @if($deliveryOffered)
                        <fieldset style="border: 0; padding: 0; margin: 0;">
                            <legend class="eb-label">Food collection</legend>
                            <div class="eb-stack" style="gap: var(--space-2); margin-top: var(--space-2);">
                                <x-payment-method name="food[method]" value="pickup" label="Pickup at the event" description="Collect with your order code" icon="pin" :checked="old('food.method', 'pickup') !== 'delivery'" />
                                <x-payment-method name="food[method]" value="delivery" label="Delivery" description="To your table or area" icon="truck" :checked="old('food.method') === 'delivery'" />
                            </div>
                        </fieldset>
                        <x-form-field name="food[delivery_location]" label="Table or area for delivery" :value="old('food.delivery_location')"
                            placeholder="e.g. Table 12, Section B" :error="$errors->first('food.delivery_location')" />
                    @else
                        <input type="hidden" name="food[method]" value="pickup">
                    @endif

                    @if($windows->isNotEmpty())
                        <div class="eb-form-group">
                            <label class="eb-label" for="pickup-window">Pickup time</label>
                            <select class="eb-input" id="pickup-window" name="food[pickup_window]">
                                <option value="">Choose a pickup time</option>
                                @foreach($windows as $window)
                                    @php $key = \App\Services\Events\EventSchedule::windowKey($window); @endphp
                                    <option value="{{ $key }}" @selected(old('food.pickup_window') === $key)>{{ $window['start'] }} – {{ $window['end'] }}</option>
                                @endforeach
                            </select>
                            @error('food.pickup_window')<div class="eb-field-error" role="alert"><span>{{ $message }}</span></div>@enderror
                        </div>
                    @endif

                    <fieldset style="border: 0; padding: 0; margin: 0;">
                        <legend class="eb-label">Dietary needs (optional)</legend>
                        <div class="eb-cluster" style="gap: var(--space-2); flex-wrap: wrap; margin-top: var(--space-2);">
                            @foreach($dietaryTags as $tag => $label)
                                <label class="eb-badge eb-badge-neutral" style="cursor: pointer;">
                                    <input type="checkbox" name="food[dietary][]" value="{{ $tag }}" @checked(in_array($tag, (array) old('food.dietary', (array) ($cart['food']['dietary'] ?? [])), true)) style="margin-right: 4px;">
                                    {{ $label }}
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                </div>
            </fieldset>
        @endif

        <h2 class="eb-text-section-title" style="margin: 0 0 var(--space-3);">Your details</h2>
        <x-form-field name="guest_name" label="Full name" :value="old('guest_name', $details['name'] ?? '')" :required="true"
            autocomplete="name" help="Shown to staff when you collect food or check in." :error="$errors->first('guest_name')" />
        <x-form-field name="guest_email" type="email" label="Email" :value="old('guest_email', $details['email'] ?? '')" :required="true"
            autocomplete="email" help="Your order confirmation and private tracking link go here." :error="$errors->first('guest_email')" />
        <x-form-field name="guest_phone" type="tel" label="Phone or WhatsApp" :value="old('guest_phone', $details['phone'] ?? '')" :required="true"
            placeholder="+1 305 555 0142" autocomplete="tel" help="We text order and payment updates here." :error="$errors->first('guest_phone')" />

        <fieldset style="border: 0; padding: 0; margin: var(--space-5) 0 0;" aria-describedby="guest-method-help">
            <legend class="eb-text-section-title eb-mb-3">Payment method</legend>
            @if($methods === [])
                <x-alert type="error">The organizer hasn't set up a way to pay yet, so orders can't be placed. Please check back later.</x-alert>
            @else
                <div class="eb-stack" style="gap: var(--space-2);">
                    @foreach($methods as $method)
                        <x-payment-method :value="$method['value']" :label="$method['label']" :description="$method['description']"
                            :icon="$method['icon']" :checked="$selectedMethod === $method['value']" name="method" required />
                    @endforeach
                </div>
                <p id="guest-method-help" class="eb-help-text" style="margin: var(--space-2) 0 0;">Your ticket shows Pending until the organizer confirms your payment.</p>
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
            <span class="eb-text-label" style="display: block;">No account needed</span>
            <button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true"
                    data-track="checkout_step" data-step="guest_details"
                    @disabled($methods === [])>Review order</button>
        </div>
    </form>
</div>
@endsection

@once
<script nonce="{{ $cspNonce ?? '' }}">
    document.addEventListener('change', function (e) {
        if (!e.target.matches('input[type="radio"][name="method"]')) { return; }
        document.querySelectorAll('[data-pay-reference]').forEach(function (el) {
            el.hidden = !el.dataset.payReference.split(',').includes(e.target.value);
        });
    });
</script>
@endonce
