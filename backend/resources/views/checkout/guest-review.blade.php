@extends('layouts.app')

@section('title', 'Review order — ' . $event->title)
@section('page-title', 'Review order')

@section('content')
@php
    $currency = $quote['currency'];
    $lines = collect($quote['lines'])->map(fn ($line) => [
        'label' => $line['quantity'] . ' × ' . $line['label'] . ($line['detail'] ? ' (' . $line['detail'] . ')' : ''),
        'amount_minor' => $line['line_total_minor'],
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
        <section class="eb-card eb-checkout-body" aria-labelledby="guest-details-heading">
            <h2 id="guest-details-heading" class="eb-text-section-title" style="margin: 0 0 var(--space-3);">Your details</h2>
            <dl class="eb-stack" style="gap: var(--space-2); margin: 0;">
                <div><dt class="eb-text-label" style="display: inline;">Name:</dt> <dd style="display: inline; margin: 0;">{{ $guest['name'] }}</dd></div>
                <div><dt class="eb-text-label" style="display: inline;">Email:</dt> <dd style="display: inline; margin: 0;">{{ $guest['email'] }}</dd></div>
                <div><dt class="eb-text-label" style="display: inline;">Phone:</dt> <dd style="display: inline; margin: 0;">{{ $guest['phone'] }}</dd></div>
                <div><dt class="eb-text-label" style="display: inline;">Payment:</dt> <dd style="display: inline; margin: 0;">{{ \App\Support\PaymentStatusPresenter::methodLabel((string) $guest['method']) }}</dd></div>
            </dl>
            <a href="{{ route('guest.checkout.show', $event) }}" class="eb-text-label" style="display: inline-block; margin-top: var(--space-3);">Edit details</a>
        </section>

        @php $guestMethod = collect($methods)->firstWhere('value', $guest['method']); @endphp
        @if($guestMethod && !empty($guestMethod['instructions']))
            <section class="eb-card eb-checkout-body" aria-labelledby="guest-pay-heading">
                <h2 id="guest-pay-heading" class="eb-text-section-title" style="margin: 0 0 var(--space-3);">How you'll pay — {{ $guestMethod['label'] }}</h2>
                <div class="eb-checkout-instructions">{!! nl2br(e($guestMethod['instructions'])) !!}</div>
                <p class="eb-help-text" style="margin: var(--space-3) 0 0;">After you place the order, your tracking page shows the amount due and where to send your reference.</p>
            </section>
        @endif

        <form method="POST" action="{{ route('guest.checkout.place', $event) }}">
            @csrf
            <input type="hidden" name="quoted_total_minor" value="{{ $totals->totalMinor() }}">
            <div class="eb-checkout-bar">
                <span><span class="eb-text-label" style="display: block;">Total</span><span class="eb-text-price">{{ \App\Support\Money::formatMinor($totals->totalMinor(), $currency) }}</span></span>
                <button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true"
                        data-track="checkout_step" data-step="place"
                        @disabled($methods === [] || $quote['problems'] !== [])>Place order</button>
            </div>
            <p class="eb-help-text" style="text-align: center; margin: var(--space-2) 0 0;">
                No account needed — we'll email your order link for tracking and your ticket.
            </p>
        </form>
    @endunless
</div>
@endsection
