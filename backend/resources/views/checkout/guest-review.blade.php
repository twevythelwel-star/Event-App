@extends('layouts.app')

@section('title', 'Review order — ' . $event->title)
@section('page-title', 'Review order')

@section('content')
@php
    $currency = $quote['currency'];
    $lines = collect($quote['lines'])->map(fn ($line) => [
        'label' => $line['quantity'] . ' × ' . $line['label'] . ($line['detail'] ? ' (' . $line['detail'] . ')' : ''),
        'amount_minor' => $line['line_total_minor'],
        'image' => $line['image'] ?? null,
        'fallback_icon' => $line['fallback_icon'] ?? null,
    ])->all();
    $totals = $quote['totals'];
@endphp
<div class="eb-checkout">
    @include('checkout._event-header')
    @include('checkout._steps', ['current' => 'Checkout'])

    @if($quote['problems'] !== [])
        <x-alert type="warning" title="Please update your order">
            <ul style="margin: 4px 0 0; padding-left: 18px;">
                @foreach($quote['problems'] as $problem)<li>{{ $problem }}</li>@endforeach
            </ul>
            <a href="{{ route('guest.checkout.show', $event) }}" style="color: inherit; font-weight: 700;">Change your order</a>
        </x-alert>
    @endif

    <section class="eb-card eb-checkout-body" aria-labelledby="guest-summary-heading">
        <h2 id="guest-summary-heading" class="eb-text-section-title" style="margin: 0 0 var(--space-3);">Your order</h2>
        @if($quote['empty'])
            <x-empty-state icon="tickets" illustration="orders" title="Nothing in your order" description="Choose tickets or food to continue."
                :action-href="route('guest.checkout.show', $event)" action-label="Choose items" />
        @else
            <x-price-summary :lines="$lines" :charges="$totals->charges" :subtotal-minor="$totals->subtotalMinor"
                :total-minor="$totals->totalMinor()" :currency="$currency" :show-graphic="true"
                note="This is the full price you will pay. Prices come from the organizer and are checked again when you place the order." />
            <a href="{{ route('guest.checkout.show', $event) }}" class="eb-text-label" style="display: inline-block; margin-top: var(--space-3);">Change order</a>

            <div class="eb-discount-code">
                @if($quote['discount_code'] ?? null)
                    <form method="POST" action="{{ route('guest.checkout.code.remove', $event) }}" class="eb-cluster">
                        @csrf @method('DELETE')
                        <span>Code <strong>{{ $quote['discount_code'] }}</strong> applied.</span>
                        <button type="submit" class="eb-btn eb-btn-ghost eb-btn-sm">Remove</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('guest.checkout.code.apply', $event) }}" class="eb-cluster" style="align-items: flex-end;">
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
        @endif
    </section>

    @unless($quote['empty'])
        @php
            $isFreeGuestOrder = $totals->totalMinor() === 0;
            $effectiveGuestMethod = $isFreeGuestOrder ? 'free' : (string) ($guest['method'] ?? '');
        @endphp
        <section class="eb-card eb-checkout-body" aria-labelledby="guest-details-heading">
            <h2 id="guest-details-heading" class="eb-text-section-title" style="margin: 0 0 var(--space-3);">Your details</h2>
            <dl class="eb-stack" style="gap: var(--space-2); margin: 0;">
                <div><dt class="eb-text-label" style="display: inline;">Name:</dt> <dd style="display: inline; margin: 0;">{{ $guest['name'] }}</dd></div>
                <div><dt class="eb-text-label" style="display: inline;">Email:</dt> <dd style="display: inline; margin: 0;">{{ $guest['email'] }}</dd></div>
                <div><dt class="eb-text-label" style="display: inline;">Phone:</dt> <dd style="display: inline; margin: 0;">{{ $guest['phone'] }}</dd></div>
                <div><dt class="eb-text-label" style="display: inline;">Payment:</dt> <dd style="display: inline; margin: 0;">{{ \App\Support\PaymentStatusPresenter::methodLabel($effectiveGuestMethod) }}</dd></div>
            </dl>
            <a href="{{ route('guest.checkout.show', $event) }}" class="eb-text-label" style="display: inline-block; margin-top: var(--space-3);">Edit details</a>
        </section>

        @php
            $guestMethod = $isFreeGuestOrder ? null : collect($methods)->firstWhere('value', $guest['method']);
            $isManualGuestMethod = !$isFreeGuestOrder && $guestMethod && ($guestMethod['kind'] ?? null) === \App\Payments\PaymentMethods::MANUAL;
            $guestRequiresRef = !empty($guestMethod['require_transfer_reference']);
            $guestRequiresSender = !empty($guestMethod['require_sender_name']);
            $guestMethodVal = (string) ($guestMethod['value'] ?? '');
            $guestRefLabel = match ($guestMethodVal) {
                'zelle' => 'Zelle confirmation number',
                'cashapp' => 'Cash App confirmation or transaction ID',
                default => 'Transfer reference',
            };
            $guestRefPlaceholder = match ($guestMethodVal) {
                'zelle' => 'e.g. Zelle confirmation #',
                'cashapp' => 'e.g. Cash App transaction ID',
                default => 'e.g. NCB-109284',
            };
            $guestSenderLabel = $guestMethodVal === 'cashapp' ? 'Sender name or $Cashtag on the payment' : 'Name on the paying account';
            $guestSenderPlaceholder = $guestMethodVal === 'cashapp' ? 'e.g. Jane Doe or $JaneDoe' : 'e.g. Jane Doe';
        @endphp
        @if($guestMethod && (!empty($guestMethod['handle']) || !empty($guestMethod['instructions'])))
            <section class="eb-card eb-checkout-body" aria-labelledby="guest-pay-heading">
                <h2 id="guest-pay-heading" class="eb-text-section-title" style="margin: 0 0 var(--space-3);">How you'll pay — {{ $guestMethod['label'] }}</h2>
                <div class="eb-checkout-instructions eb-stack" style="gap: var(--space-2);">
                    <div>Amount to send: <strong>{{ \App\Support\Money::formatMinor($totals->totalMinor(), $currency) }}</strong></div>
                    @if(!empty($guestMethod['handle']))
                        <div class="eb-cluster" style="justify-content: space-between; gap: var(--space-2); flex-wrap: wrap;">
                            <span>Send to {{ $guestMethod['value'] === 'cashapp' ? 'Cash App $Cashtag' : 'Zelle' }}: <strong class="eb-text-ticket-code">{{ $guestMethod['handle'] }}</strong></span>
                            <button type="button" class="eb-btn eb-btn-secondary eb-btn-sm" data-csp-click="copy" data-csp-copy="{{ $guestMethod['handle'] }}" data-csp-copied="Copied ✓">Copy</button>
                        </div>
                    @endif
                    @if(!empty($guestMethod['instructions']))
                        <div>{!! nl2br(e($guestMethod['instructions'])) !!}</div>
                    @endif
                </div>
                <p class="eb-help-text" style="margin: var(--space-3) 0 0;">After you place the order, your tracking page also shows the amount due and your payment verification status.</p>
            </section>
        @endif

        <form method="POST" action="{{ route('guest.checkout.place', $event) }}" class="eb-stack" style="gap: var(--space-3);">
            @csrf
            <input type="hidden" name="quoted_total_minor" value="{{ $totals->totalMinor() }}">
            @if($isManualGuestMethod)
                <section class="eb-card eb-checkout-body" aria-labelledby="guest-verify-heading">
                    <h2 id="guest-verify-heading" class="eb-text-section-title" style="margin: 0 0 var(--space-2);">Payment verification</h2>
                    <p class="eb-help-text" style="margin: 0 0 var(--space-3);">
                        @if($guestRequiresRef || $guestRequiresSender)
                            Send {{ \App\Support\Money::formatMinor($totals->totalMinor(), $currency) }} using the organizer's details above, then confirm your transfer reference below before placing the order.
                        @else
                            Enter your confirmation number below if you already sent payment, or leave blank and submit it on your tracking page afterward.
                        @endif
                    </p>
                    <div class="eb-stack" style="gap: var(--space-3);">
                        <x-form-field name="payment_reference"
                            :label="$guestRequiresRef ? $guestRefLabel : ($guestRefLabel . ' (optional)')"
                            :value="old('payment_reference', $guest['payment_reference'] ?? '')"
                            :required="$guestRequiresRef"
                            :placeholder="$guestRefPlaceholder"
                            :error="$errors->first('payment_reference')" />
                        <x-form-field name="sender_name"
                            :label="$guestRequiresSender ? $guestSenderLabel : ($guestSenderLabel . ' (optional)')"
                            :value="old('sender_name', $guest['sender_name'] ?? '')"
                            :required="$guestRequiresSender"
                            :placeholder="$guestSenderPlaceholder"
                            :error="$errors->first('sender_name')" />
                    </div>
                </section>
            @endif
            @include('checkout._intake-fields')

            <div class="eb-checkout-bar">
                <span><span class="eb-text-label" style="display: block;">Total</span><span class="eb-text-price">{{ \App\Support\Money::formatMinor($totals->totalMinor(), $currency) }}</span></span>
                <button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true"
                        data-track="checkout_step" data-step="place"
                        @disabled((!$isFreeGuestOrder && $methods === []) || $quote['problems'] !== [])>{{ $isFreeGuestOrder ? 'Complete registration' : 'Place order' }}</button>
            </div>
            <p class="eb-help-text" style="text-align: center; margin: var(--space-2) 0 0;">
                No account needed — we'll email your order link for tracking and your ticket.
            </p>
        </form>
    @endunless
</div>
@endsection
