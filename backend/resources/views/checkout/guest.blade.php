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
    $manualMethods = collect($methods)
        ->filter(fn ($m) => \App\Payments\PaymentMethods::kind($m['value']) === \App\Payments\PaymentMethods::MANUAL);
    $manualValues = $manualMethods->pluck('value');
    $requiresRef = $manualMethods->contains(fn ($m) => !empty($m['require_transfer_reference']));
    $requiresSender = $manualMethods->contains(fn ($m) => !empty($m['require_sender_name']));
    $manualSelected = $selectedMethod !== null && $manualValues->contains($selectedMethod);
    $hasZelle = $manualValues->contains('zelle');
    $hasCashApp = $manualValues->contains('cashapp');
    $refBaseLabel = match (true) {
        $hasZelle && $hasCashApp => 'Zelle / Cash App confirmation number',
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
            @php
                $guestTicketCover = $event->hasFlyer() ? $event->coverImage() : null;
                $guestTicketThumbUrl = $guestTicketCover?->src ?? '';
            @endphp
            <fieldset style="border: 0; padding: 0; margin: 0 0 var(--space-5);">
                <legend class="eb-text-section-title eb-mb-3">Tickets</legend>
                <div class="eb-stack" style="gap: var(--space-3);">
                    @foreach($tiers as $tier)
                        <div class="eb-cluster eb-guest-item-row" data-guest-choice data-choice-name="{{ $tier['name'] }}" data-thumb-url="{{ $guestTicketThumbUrl }}" data-fallback-icon="ticket" style="justify-content: space-between; gap: var(--space-3); flex-wrap: wrap;">
                            <div class="eb-cluster" style="gap: var(--space-3); min-width: 0; flex: 1;">
                                @if($guestTicketCover)
                                    <span class="eb-checkout-item-media" aria-hidden="true">
                                        <x-responsive-image :image="$guestTicketCover" sizes="44px" alt="" class="eb-checkout-item-thumb" />
                                    </span>
                                @else
                                    <span class="eb-option-thumb-icon eb-checkout-item-icon" aria-hidden="true">
                                        <x-icon name="ticket" :size="18" />
                                    </span>
                                @endif
                                <div style="min-width: 0;">
                                    <strong>{{ $tier['name'] }}</strong>
                                    @if($tier['description'])<div class="eb-help-text">{{ \Illuminate\Support\Str::limit($tier['description'], 120) }}</div>@endif
                                    <div class="eb-help-text">
                                        {{ $money($tier['price_minor']) }} each
                                        @if(!$tier['on_sale']) · {{ $tier['sale_window'] === 'ended' ? 'Sales ended' : 'Not on sale yet' }}
                                        @elseif($tier['available'] !== null) · {{ $tier['available'] }} left @endif
                                    </div>
                                </div>
                            </div>
                            <div class="eb-form-group" style="margin: 0; width: 110px;">
                                <label class="eb-label" for="tier-{{ $tier['id'] }}">Qty</label>
                                <input class="eb-input" id="tier-{{ $tier['id'] }}" name="tiers[{{ $tier['id'] }}]" type="number" data-guest-qty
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
                        @php
                            $guestItemImg = $item['image'] ?? null;
                            $guestSample = $guestItemImg ? \App\Support\ImageSubjects::sample($guestItemImg->src) : null;
                            $guestSmallWebp = $guestSample ? \App\Support\ImageSubjects::optimizedPath($guestSample['file'], 'small', 'webp') : null;
                            $guestThumbUrl = ($guestSmallWebp && is_file(public_path($guestSmallWebp))) ? '/' . $guestSmallWebp : ($guestItemImg?->src ?? '');
                            $guestIcon = $item['fallback_icon'] ?? 'utensils';
                        @endphp
                        <div class="eb-cluster eb-guest-item-row" data-guest-choice data-choice-name="{{ $item['name'] }}" data-thumb-url="{{ $guestThumbUrl }}" data-thumb-pos="{{ $guestItemImg?->objectPosition() ?? '50% 50%' }}" data-fallback-icon="{{ $guestIcon }}" style="justify-content: space-between; gap: var(--space-3); flex-wrap: wrap;">
                            <div class="eb-cluster" style="gap: var(--space-3); min-width: 0; flex: 1;">
                                @if($guestItemImg)
                                    <span class="eb-checkout-item-media" aria-hidden="true">
                                        <x-responsive-image :image="$guestItemImg" sizes="44px" alt="" class="eb-checkout-item-thumb" />
                                    </span>
                                @else
                                    <span class="eb-option-thumb-icon eb-checkout-item-icon" aria-hidden="true">
                                        <x-icon :name="$guestIcon" :size="18" />
                                    </span>
                                @endif
                                <div style="min-width: 0;">
                                    <strong>{{ $item['name'] }}</strong>
                                    <div class="eb-help-text">
                                        {{ $money($item['price_minor']) }} each
                                        @if($item['available_stock'] !== null) · {{ $item['available_stock'] }} left @endif
                                        @if($item['max_per_order'] > 0) · max {{ $item['max_per_order'] }} @endif
                                    </div>
                                </div>
                            </div>
                            <div class="eb-form-group" style="margin: 0; width: 110px;">
                                <label class="eb-label" for="item-{{ $item['id'] }}">Qty</label>
                                <input class="eb-input" id="item-{{ $item['id'] }}" name="items[{{ $item['id'] }}]" type="number" data-guest-qty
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

        <div class="eb-checkout-selected-strip" data-guest-selected-strip aria-live="polite" hidden style="margin: 0 0 var(--space-5);">
            <span class="eb-text-label" style="display: block; margin-bottom: var(--space-2);">Selected for your order</span>
            <ul class="eb-checkout-selected-list" data-guest-selected-list></ul>
            <template data-guest-icon-templates>
                @foreach(['ticket', 'utensils', 'fish', 'cup', 'cake', 'leaf', 'package', 'wheat'] as $gIcon)
                    <span data-icon-key="{{ $gIcon }}"><x-icon :name="$gIcon" :size="15" /></span>
                @endforeach
            </template>
        </div>

        <h2 class="eb-text-section-title" style="margin: 0 0 var(--space-3);">Your details</h2>
        <x-form-field name="guest_name" label="Full name" :value="old('guest_name', $details['name'] ?? '')" :required="true"
            autocomplete="name" help="Shown to staff when you collect food or check in." :error="$errors->first('guest_name')" />
        <x-form-field name="guest_email" type="email" label="Email" :value="old('guest_email', $details['email'] ?? '')" :required="true"
            autocomplete="email" help="Your order confirmation and private tracking link go here." :error="$errors->first('guest_email')" />
        <x-form-field name="guest_phone" type="tel" label="Phone or WhatsApp" :value="old('guest_phone', $details['phone'] ?? '')" :required="true"
            placeholder="+1 305 555 0142" autocomplete="tel" help="We text order and payment updates here." :error="$errors->first('guest_phone')" />

        @php
            $hasFreeGuestOption = collect($tiers)->contains(fn ($t) => (int) ($t['price_minor'] ?? 1) === 0)
                || $food->contains(fn ($f) => (int) ($f['price_minor'] ?? 1) === 0);
        @endphp
        <fieldset style="border: 0; padding: 0; margin: var(--space-5) 0 0;" aria-describedby="guest-method-help">
            <legend class="eb-text-section-title eb-mb-3">Payment method</legend>
            @if($methods === [] && $hasFreeGuestOption)
                <input type="hidden" name="method" value="free">
                <x-alert type="info" title="Free registration available">
                    Free tickets don't need a payment method — continue to review and get your QR pass right away.
                </x-alert>
            @elseif($methods === [])
                <x-alert type="error">The organizer hasn't set up a way to pay yet, so orders can't be placed. Please check back later.</x-alert>
            @else
                <div class="eb-stack" style="gap: var(--space-2);">
                    @foreach($methods as $method)
                        <x-payment-method :value="$method['value']" :label="$method['label']" :description="$method['description']"
                            :icon="$method['icon']" :checked="$selectedMethod === $method['value']" name="method" required />
                    @endforeach
                </div>
                @foreach($methods as $method)
                    @if(!empty($method['handle']) || !empty($method['instructions']))
                        <div class="eb-mt-3" data-pay-instructions="{{ $method['value'] }}" @if($selectedMethod !== $method['value']) hidden @endif>
                            <p class="eb-text-label" style="margin: 0 0 4px;">{{ $method['label'] }} — how to pay</p>
                            <div class="eb-checkout-instructions eb-stack" style="gap: var(--space-2);">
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
                <p id="guest-method-help" class="eb-help-text" style="margin: var(--space-2) 0 0;">Your order shows Pending until the organizer verifies your payment.</p>
                @error('method')<p class="eb-field-error" role="alert">{{ $message }}</p>@enderror
            @endif
        </fieldset>

        @if($manualValues->isNotEmpty())
            <fieldset class="eb-fieldset eb-mt-4" data-pay-reference="{{ $manualValues->implode(',') }}"
                      @if(!$manualSelected) hidden @endif>
                <legend class="eb-text-label">Payment verification</legend>
                <p class="eb-help-text" style="margin-top: 0;">
                    @if($requiresRef || $requiresSender)
                        You can enter your transfer confirmation details now, or on the next screen after reviewing your exact order total.
                    @else
                        Already sent a transfer? Add the confirmation details below, or submit them from your tracking link after ordering.
                    @endif
                </p>
                <div class="eb-stack" style="gap: var(--space-3);">
                    <x-form-field name="payment_reference"
                        :label="$requiresRef ? $refBaseLabel : ($refBaseLabel . ' (optional)')"
                        :value="old('payment_reference', $details['payment_reference'] ?? '')"
                        :placeholder="$refPlaceholder"
                        :error="$errors->first('payment_reference')" />
                    <x-form-field name="sender_name"
                        :label="$requiresSender ? $senderBaseLabel : ($senderBaseLabel . ' (optional)')"
                        :value="old('sender_name', $details['sender_name'] ?? '')"
                        :placeholder="$senderPlaceholder"
                        :error="$errors->first('sender_name')" />
                </div>
            </fieldset>
        @endif

        <div class="eb-checkout-bar">
            <span class="eb-text-label" style="display: block;">No account needed</span>
            <button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true"
                    data-track="checkout_step" data-step="guest_details"
                    @disabled($methods === [] && !$hasFreeGuestOption)>Review order</button>
        </div>
    </form>
</div>
@endsection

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

    document.addEventListener('DOMContentLoaded', function () {
        var strip = document.querySelector('[data-guest-selected-strip]');
        var list = document.querySelector('[data-guest-selected-list]');
        var iconTpl = document.querySelector('template[data-guest-icon-templates]');
        if (!strip || !list) { return; }
        function syncGuestSelected() {
            list.innerHTML = '';
            var count = 0;
            document.querySelectorAll('[data-guest-choice]').forEach(function (row) {
                var input = row.querySelector('[data-guest-qty]');
                var n = parseInt((input && input.value) || '0', 10);
                row.classList.toggle('is-selected', n > 0);
                if (!isFinite(n) || n <= 0) { return; }
                count += n;
                var li = document.createElement('li');
                li.className = 'eb-checkout-selected-chip';
                if (row.dataset.thumbUrl) {
                    var wrap = document.createElement('span');
                    wrap.className = 'eb-checkout-item-media eb-checkout-item-media--sm';
                    wrap.setAttribute('aria-hidden', 'true');
                    var img = document.createElement('img');
                    img.src = row.dataset.thumbUrl;
                    img.alt = '';
                    img.width = 36;
                    img.height = 36;
                    img.loading = 'lazy';
                    img.decoding = 'async';
                    img.className = 'eb-checkout-item-thumb';
                    img.style.objectPosition = row.dataset.thumbPos || '50% 50%';
                    wrap.appendChild(img);
                    li.appendChild(wrap);
                } else {
                    var iconWrap = document.createElement('span');
                    iconWrap.className = 'eb-option-thumb-icon eb-checkout-item-icon eb-checkout-item-icon--sm';
                    iconWrap.setAttribute('aria-hidden', 'true');
                    if (iconTpl) {
                        var iconKey = row.dataset.fallbackIcon || 'utensils';
                        var src = iconTpl.content.querySelector('[data-icon-key="' + iconKey + '"]') || iconTpl.content.querySelector('[data-icon-key="utensils"]');
                        if (src && src.firstElementChild) { iconWrap.appendChild(src.firstElementChild.cloneNode(true)); }
                    }
                    li.appendChild(iconWrap);
                }
                var label = document.createElement('span');
                label.className = 'eb-checkout-selected-chip-label';
                label.textContent = n + ' × ' + (row.dataset.choiceName || 'Item');
                li.appendChild(label);
                list.appendChild(li);
            });
            strip.hidden = count === 0;
        }
        document.addEventListener('input', function (e) {
            if (e.target && e.target.matches('[data-guest-qty]')) { syncGuestSelected(); }
        });
        document.addEventListener('change', function (e) {
            if (e.target && e.target.matches('[data-guest-qty]')) { syncGuestSelected(); }
        });
        syncGuestSelected();
    });
</script>
@endonce
