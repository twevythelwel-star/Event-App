@extends('layouts.app')

@section('title', 'Checkout — ' . $event->title)
@section('page-title', 'Checkout')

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
    $selectedMethod = old('method', count($methods) === 1 ? $methods[0]['value'] : null);
    // Transfer reference fields only apply to manual methods (Zelle, Cash App, bank) — never card or cash.
    $manualMethods = collect($methods)
        ->filter(fn ($m) => \App\Payments\PaymentMethods::kind($m['value']) === \App\Payments\PaymentMethods::MANUAL);
    $manualValues = $manualMethods->pluck('value');
    $requiresRef = $manualMethods->contains(fn ($m) => !empty($m['require_transfer_reference']));
    $requiresSender = $manualMethods->contains(fn ($m) => !empty($m['require_sender_name']));
    $manualSelected = $selectedMethod !== null && $manualValues->contains($selectedMethod);
    $hasZelle = $manualValues->contains('zelle');
    $hasCashApp = $manualValues->contains('cashapp');
    $refBaseLabel = match (true) {
        $hasZelle && $hasCashApp => 'Zelle / Cash App confirmation or transaction number',
        $hasZelle => 'Zelle confirmation number',
        $hasCashApp => 'Cash App confirmation or transaction ID',
        default => 'Transfer reference',
    };
    $refPlaceholder = match (true) {
        $hasZelle && $hasCashApp => 'e.g. Zelle confirmation # or Cash App transaction ID',
        $hasZelle => 'e.g. Zelle confirmation #',
        $hasCashApp => 'e.g. Cash App transaction ID',
        default => 'e.g. NCB-109284',
    };
    $senderBaseLabel = $hasCashApp ? 'Sender name or $Cashtag on the payment' : 'Name on the paying account';
    $senderPlaceholder = $hasCashApp ? 'e.g. Jane Doe or $JaneDoe' : 'e.g. Jane Doe';
    $manualSummaryNames = $manualMethods->pluck('label')->join(', ', ' or ');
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

            @include('checkout._intake-fields')

            @php $isFreeOrder = $totals->totalMinor() === 0; @endphp
            @if($isFreeOrder)
                <input type="hidden" name="method" value="free">
                <div class="eb-mt-5">
                    <x-alert type="info" title="No payment needed">
                        This registration is free — confirm below and your admission QR pass is issued right away.
                    </x-alert>
                </div>
            @else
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
                        {{-- Transfer destination & instructions appear as soon as Zelle, Cash App, or bank is picked. --}}
                        @foreach($methods as $method)
                            @if(!empty($method['handle']) || !empty($method['instructions']))
                                <div class="eb-mt-3" data-pay-instructions="{{ $method['value'] }}" @if($selectedMethod !== $method['value']) hidden @endif>
                                    <p class="eb-text-label" style="margin: 0 0 4px;">{{ $method['label'] }} — how to pay</p>
                                    <div class="eb-checkout-instructions eb-stack" style="gap: var(--space-2);">
                                        <div>Amount to send: <strong>{{ \App\Support\Money::formatMinor($totals->totalMinor(), $currency) }}</strong></div>
                                        @if(!empty($method['handle']))
                                            <div class="eb-cluster" style="justify-content: space-between; gap: var(--space-2); flex-wrap: wrap;">
                                                <span>Send to {{ $method['value'] === 'cashapp' ? 'Cash App $Cashtag' : 'Zelle' }}: <strong class="eb-text-ticket-code">{{ $method['handle'] }}</strong></span>
                                                <button type="button" class="eb-btn eb-btn-secondary eb-btn-sm" data-csp-click="copy" data-csp-copy="{{ $method['handle'] }}" data-csp-copied="Copied ✓">Copy</button>
                                            </div>
                                        @endif
                                        @if(!empty($method['instructions']))
                                            <div>{!! nl2br(e($method['instructions'])) !!}</div>
                                        @endif
                                    </div>
                                </div>
                            @endif
                        @endforeach
                        <p id="method-help" class="eb-help-text" style="margin: var(--space-2) 0 0;">Your order shows Pending until the organizer verifies your payment.</p>
                        @error('method')<p class="eb-field-error" role="alert">{{ $message }}</p>@enderror
                    @endif
                </fieldset>

                @if($manualValues->isNotEmpty())
                    <fieldset class="eb-fieldset eb-mt-4" data-pay-reference="{{ $manualValues->implode(',') }}"
                              @if(!$manualSelected) hidden @endif>
                        <legend class="eb-text-label">Payment verification</legend>
                        <p class="eb-help-text" style="margin-top: 0;">
                            @if($requiresRef || $requiresSender)
                                Send {{ \App\Support\Money::formatMinor($totals->totalMinor(), $currency) }} using the organizer's {{ $manualSummaryNames }} details above, then enter your confirmation details below to place your order.
                            @else
                                Already sent your {{ $manualSummaryNames }} payment? Add your confirmation details below now, or leave blank and submit them from your order page after placing the order.
                            @endif
                        </p>
                        <div class="eb-stack" style="gap: var(--space-3);">
                            <x-form-field name="payment_reference"
                                :label="$requiresRef ? $refBaseLabel : ($refBaseLabel . ' (optional)')"
                                :value="old('payment_reference')"
                                :required="$requiresRef && $manualSelected"
                                :placeholder="$refPlaceholder"
                                help="Found on your bank or payment app receipt."
                                :error="$errors->first('payment_reference')" />
                            <x-form-field name="sender_name"
                                :label="$requiresSender ? $senderBaseLabel : ($senderBaseLabel . ' (optional)')"
                                :value="old('sender_name')"
                                :required="$requiresSender && $manualSelected"
                                :placeholder="$senderPlaceholder"
                                :error="$errors->first('sender_name')" />
                        </div>
                    </fieldset>
                @endif
            @endif

            <div class="eb-checkout-bar">
                <span><span class="eb-text-label" style="display: block;">Total</span><span class="eb-text-price">{{ \App\Support\Money::formatMinor($totals->totalMinor(), $currency) }}</span></span>
                <button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true"
                        data-track="checkout_step" data-step="place"
                        @disabled((!$isFreeOrder && $methods === []) || $quote['problems'] !== [])>{{ $isFreeOrder ? 'Complete registration' : 'Place order' }}</button>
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
            var show = el.dataset.payReference.split(',').includes(e.target.value);
            el.hidden = !show;
            var refInput = el.querySelector('[name="payment_reference"]');
            var senderInput = el.querySelector('[name="sender_name"]');
            if (refInput) { refInput.required = show && @json($requiresRef); }
            if (senderInput) { senderInput.required = show && @json($requiresSender); }
        });
    });
</script>
@endonce
@endsection
