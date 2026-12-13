@extends('layouts.app')

@section('title', 'Order from '.$organizer->name.' — EventBite')
@section('page-title', 'Order from '.$organizer->name)
@section('meta-description', 'Order pickup, delivery or preorder from '.$organizer->name.' on EventBite.')

@section('content')
@php
    $modes = $profile->orderingModes();
    $modeLabels = ['pickup' => 'Pickup', 'delivery' => 'Delivery', 'preorder' => 'Preorder'];
    $modeNotes = ['pickup' => $profile->pickup_instructions, 'delivery' => $profile->delivery_notes, 'preorder' => $profile->preorder_note];
    $dietaryLabels = ['vegetarian' => 'Vegetarian', 'vegan' => 'Vegan', 'gluten_free' => 'Gluten-free', 'halal' => 'Halal', 'spicy' => 'Spicy', 'local_favourite' => 'Local favourite'];
    $lineIndex = 0;
@endphp

<div class="eb-checkout iu-max-width-1040px">
    <p class="eb-text-supporting"><a href="{{ route('organizers.show', $organizer->slug) }}">&larr; Back to {{ $organizer->name }}</a></p>

    @if($errors->any())
        <div class="eb-card eb-checkout-body" role="alert">
            <p class="iu-margin-0" style="color: var(--color-danger, #b3261e);">{{ $errors->first() }}</p>
        </div>
    @endif

    <form method="POST" action="{{ route('organizers.order.place', $organizer->slug) }}">
        @csrf
        <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">

        <div class="eb-grid-2" style="align-items:start;">
            <div>
                <h2 class="eb-text-section-title iu-margin-0-0-var-space-3">How would you like it?</h2>
                <section class="eb-card eb-checkout-body iu-margin-bottom-var-space-4">
                    <div class="eb-cluster iu-gap-var-space-3" role="radiogroup" aria-label="Fulfilment method">
                        @foreach($modes as $mode)
                            <label class="eb-card iu-padding-var-space-3" style="cursor:pointer;">
                                <input type="radio" name="fulfillment_method" value="{{ $mode }}" class="js-mode" @checked(old('fulfillment_method', 'pickup') === $mode || ($loop->first && old('fulfillment_method') === null))>
                                <strong>{{ $modeLabels[$mode] ?? ucfirst($mode) }}</strong>
                                @if($modeNotes[$mode])<p class="eb-help-text iu-margin-2px-0-0">{{ $modeNotes[$mode] }}</p>@endif
                            </label>
                        @endforeach
                    </div>

                    <div class="js-mode-panel" data-mode="preorder" style="display:none;">
                        <label class="eb-text-label" for="preorder_for">Ready-by time</label>
                        <input type="datetime-local" id="preorder_for" name="preorder_for" class="eb-input" value="{{ old('preorder_for') }}" min="{{ now()->addHour()->format('Y-m-d\TH:i') }}">
                    </div>
                    <div class="js-mode-panel" data-mode="delivery" style="display:none;">
                        <label class="eb-text-label" for="delivery_location">Delivery address</label>
                        <input type="text" id="delivery_location" name="delivery_location" class="eb-input" maxlength="200" placeholder="Street, city, postcode" value="{{ old('delivery_location') }}">
                    </div>
                </section>

                <h2 class="eb-text-section-title iu-margin-0-0-var-space-3">Your details</h2>
                <section class="eb-card eb-checkout-body iu-margin-bottom-var-space-4">
                    <div class="eb-stack" style="display:grid;gap:12px;">
                        <div>
                            <label class="eb-text-label" for="customer_name">Name</label>
                            <input type="text" id="customer_name" name="customer_name" class="eb-input" required maxlength="120" value="{{ old('customer_name', $user?->name) }}">
                        </div>
                        <div>
                            <label class="eb-text-label" for="customer_phone">Phone</label>
                            <input type="tel" id="customer_phone" name="customer_phone" class="eb-input" required maxlength="40" value="{{ old('customer_phone', $user?->phone) }}">
                        </div>
                        @if($user)
                            <p class="eb-help-text iu-margin-0">Ordering as <strong>{{ $user->email }}</strong>. <label style="display:inline;"><input type="checkbox" name="is_guest" value="1" @checked(old('is_guest'))> Order as a guest instead</label></p>
                            <input type="hidden" name="guest_email" value="{{ old('guest_email', $user->email) }}">
                        @else
                            <div>
                                <label class="eb-text-label" for="guest_email">Email for your order confirmation</label>
                                <input type="email" id="guest_email" name="guest_email" class="eb-input" required maxlength="190" value="{{ old('guest_email') }}">
                                <input type="hidden" name="is_guest" value="1">
                            </div>
                        @endif
                        <div>
                            <span class="eb-text-label">Dietary needs <span class="eb-help-text">(optional)</span></span>
                            <div class="eb-cluster iu-gap-var-space-2 iu-flex-wrap-wrap">
                                @foreach($dietaryLabels as $tag => $label)
                                    <label class="eb-badge eb-badge-neutral" style="cursor:pointer;">
                                        <input type="checkbox" name="dietary_requirements[]" value="{{ $tag }}" @checked(in_array($tag, (array) old('dietary_requirements', []), true))> {{ $label }}
                                    </label>
                                @endforeach
                            </div>
                        </div>
                        <div>
                            <label class="eb-text-label" for="notes">Notes for the kitchen <span class="eb-help-text">(optional)</span></label>
                            <textarea id="notes" name="notes" class="eb-input" rows="2" maxlength="1000">{{ old('notes') }}</textarea>
                        </div>
                    </div>
                </section>
            </div>

            <div>
                <h2 class="eb-text-section-title iu-margin-0-0-var-space-3">Menu</h2>
                @foreach($menu as $category => $items)
                    <section class="eb-card eb-checkout-body iu-margin-bottom-var-space-3" aria-label="{{ $category }}">
                        <h3 class="eb-card-title card-title iu-margin-0-0-var-space-2">{{ $category }}</h3>
                        <ul class="eb-stack iu-list-style-none iu-margin-0 iu-padding-0" style="display:grid;gap:14px;">
                            @foreach($items as $item)
                                @php($lineIndex++)
                                @php($oldLine = old('items.'.$lineIndex) ?? old('items')[$item->id] ?? [])
                                <li>
                                    <input type="hidden" name="items[{{ $lineIndex }}][restaurant_menu_item_id]" value="{{ $item->id }}">
                                    <div class="iu-display-flex iu-justify-content-space-between iu-gap-var-space-2">
                                        <div class="iu-flex-1">
                                            <strong>{{ $item->name }}</strong>
                                            <span class="iu-font-weight-700">{{ $item->formattedPrice() }}</span>
                                            @if($item->description)<p class="eb-text-supporting iu-margin-2px-0-0">{{ $item->description }}</p>@endif
                                            @if($item->portion_size)<p class="eb-help-text iu-margin-2px-0-0">{{ $item->portion_size }}</p>@endif
                                            @if(! empty($item->options))
                                                <div class="eb-cluster iu-gap-var-space-2 iu-flex-wrap-wrap iu-margin-top-2px">
                                                    @foreach($item->options as $option)
                                                        <label class="eb-badge eb-badge-info" style="cursor:pointer;">
                                                            <input type="checkbox" name="items[{{ $lineIndex }}][options][]" value="{{ $option['name'] }}"
                                                                @checked(in_array($option['name'], (array) ($oldLine['options'] ?? []), true))>
                                                            {{ $option['name'] }} +{{ \App\Support\Money::formatMinor((int) $option['price_minor'], $currency) }}
                                                        </label>
                                                    @endforeach
                                                </div>
                                            @endif
                                            <input type="text" name="items[{{ $lineIndex }}][special_instructions]" class="eb-input iu-margin-top-2px" maxlength="300"
                                                placeholder="Notes for this dish (optional)" value="{{ $oldLine['special_instructions'] ?? '' }}">
                                        </div>
                                        <input type="number" name="items[{{ $lineIndex }}][quantity]" class="eb-input" style="width:76px;" min="0" max="50" value="{{ $oldLine['quantity'] ?? 0 }}" aria-label="Quantity of {{ $item->name }}">
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endforeach

                <h2 class="eb-text-section-title iu-margin-0-0-var-space-3">Payment</h2>
                <section class="eb-card eb-checkout-body iu-margin-bottom-var-space-4">
                    <div class="eb-stack" style="display:grid;gap:10px;">
                        @foreach($paymentMethods as $method)
                            <label class="eb-card iu-padding-var-space-3" style="cursor:pointer;">
                                <span class="iu-display-flex iu-align-items-center iu-gap-var-space-2">
                                    <input type="radio" name="method" value="{{ $method['value'] }}" @checked(old('method', $paymentMethods[0]['value'] ?? 'cash') === $method['value'])>
                                    <strong>{{ $method['label'] }}</strong>
                                </span>
                                @if($method['description'])<p class="eb-help-text iu-margin-2px-0-0">{{ $method['description'] }}</p>@endif
                                @if($method['instructions'])<p class="eb-help-text iu-margin-2px-0-0">{{ $method['instructions'] }}</p>@endif
                                @if($method['handle'])<p class="eb-help-text iu-margin-2px-0-0">{{ $method['handle'] }}</p>@endif
                            </label>
                        @endforeach
                        <div class="eb-grid-2">
                            <div>
                                <label class="eb-text-label" for="payment_reference">Transfer / payment reference <span class="eb-help-text">(if paying by bank or app)</span></label>
                                <input type="text" id="payment_reference" name="payment_reference" class="eb-input" maxlength="100" value="{{ old('payment_reference') }}">
                            </div>
                            <div>
                                <label class="eb-text-label" for="sender_name">Name on the payment</label>
                                <input type="text" id="sender_name" name="sender_name" class="eb-input" maxlength="120" value="{{ old('sender_name') }}">
                            </div>
                        </div>
                    </div>
                </section>

                <button type="submit" class="eb-btn eb-btn-primary iu-width-100">Place order</button>
                <p class="eb-help-text iu-text-align-center">Payment is confirmed by the restaurant before your order starts.</p>
            </div>
        </div>
    </form>
</div>
@endsection

@push('scripts')
<script>
(function () {
    var radios = document.querySelectorAll('input.js-mode');
    var panels = document.querySelectorAll('.js-mode-panel');
    function sync() {
        var mode = document.querySelector('input.js-mode:checked');
        mode = mode ? mode.value : '';
        panels.forEach(function (p) { p.style.display = p.dataset.mode === mode ? '' : 'none'; });
    }
    radios.forEach(function (r) { r.addEventListener('change', sync); });
    sync();
})();
</script>
@endpush
