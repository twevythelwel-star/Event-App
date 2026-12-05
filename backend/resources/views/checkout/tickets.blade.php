@extends('layouts.app')

@section('title', 'Tickets — ' . $event->title)
@section('page-title', 'Choose tickets')

@section('content')
<div class="eb-checkout">
    @include('checkout._event-header')
    @include('checkout._steps', ['current' => 'Tickets'])

    <form method="POST" action="{{ route('checkout.tickets.save', $event) }}" class="eb-checkout-body">
        @csrf
        <section aria-labelledby="tickets-heading" class="eb-stack" style="gap: var(--space-3);">
            <div class="eb-food-section-header">
                <div>
                    <span class="eb-food-section-kicker"><x-icon name="ticket" :size="13" /> Digital Event Passes</span>
                    <h2 id="tickets-heading" class="eb-text-section-title" style="margin: 2px 0 0;">Tickets</h2>
                </div>
                <span class="eb-badge eb-badge-neutral">{{ count($tiers) }} {{ \Illuminate\Support\Str::plural('tier', count($tiers)) }}</span>
            </div>

            @php
                $ticketPassCover = $event->hasFlyer() ? $event->coverImage() : null;
                $ticketPassThumbUrl = $ticketPassCover?->src ?? '';
                $ticketPassThumbPos = $ticketPassCover?->objectPosition() ?? '50% 35%';
            @endphp
            @foreach($tiers as $tier)
                @php
                    $rawTier = collect(is_array($event->ticket_tiers) ? $event->ticket_tiers : [])->firstWhere('id', $tier['id']) ?? [];
                    $tierAccent = $rawTier['accentColor'] ?? 'indigo';
                    $tierCategory = $tier['category'] ?? ($rawTier['category'] ?? null);
                @endphp
                <div class="eb-checkout-row eb-tier-pass-row" data-ticket-tier-row data-tier-name="{{ $tier['name'] }}" data-thumb-url="{{ $ticketPassThumbUrl }}" data-thumb-pos="{{ $ticketPassThumbPos }}" data-accent="{{ $tierAccent }}" @unless($tier['on_sale']) aria-disabled="true" @endunless>
                    @if($ticketPassCover)
                        <span class="eb-checkout-item-media" aria-hidden="true">
                            <x-responsive-image :image="$ticketPassCover" sizes="44px" alt="" class="eb-checkout-item-thumb" />
                        </span>
                    @else
                        <span class="eb-option-thumb-icon eb-checkout-item-icon" aria-hidden="true">
                            <x-icon name="ticket" :size="18" />
                        </span>
                    @endif
                    <div class="eb-tier-pass-info" style="min-width: 0; flex: 1;">
                        <div class="eb-cluster" style="gap: var(--space-2); align-items: center;">
                            <h3 class="eb-text-card-title eb-m-0">{{ $tier['name'] }}</h3>
                            @if($tierCategory)
                                <span class="eb-badge eb-badge-purple">{{ $tierCategory }}</span>
                            @endif
                            @if($tier['early_bird'] ?? false)
                                <span class="eb-badge eb-badge-success">Early-bird price</span>
                            @endif
                        </div>

                        @if($tier['description'])
                            <p class="eb-text-supporting eb-clamp-2" style="margin: 4px 0 0;">{{ $tier['description'] }}</p>
                        @endif
                        @if(!empty($tier['entry_window']))
                            <p class="eb-help-text" style="margin: 4px 0 0;"><x-icon name="clock" size="sm" /> Entry slot: {{ $tier['entry_window'] }}</p>
                        @endif

                        <div class="eb-tier-price-row" style="margin: 8px 0 0; display: flex; flex-wrap: wrap; align-items: center; gap: 8px;">
                            <span class="eb-food-price-pill">
                                <span class="eb-text-price">{{ \App\Support\Money::formatMinor($tier['price_minor'], $tier['currency']) }}</span>
                            </span>
                            <x-tier-availability :tier="$tier" />
                        </div>

                        {{-- Smarter ticketing, said plainly: price steps, group prices, bundles, releases, holds. --}}
                        @if(!empty($tier['price_step']) && !$tier['price_step']['is_last'])
                            <p class="eb-help-text" style="margin: 4px 0 0;">{{ $tier['price_step']['left_at_price'] }} left at this price; the price goes up after that.</p>
                        @endif
                        @foreach($tier['group_discounts'] ?? [] as $rule)
                            <p class="eb-help-text" style="margin: 4px 0 0;">Buy {{ $rule['min_quantity'] }} or more: {{ $rule['percent'] }}% off each.</p>
                        @endforeach
                        @if(!empty($tier['bundle_items']))
                            <p class="eb-help-text" style="margin: 4px 0 0;">Includes food, collected with your ticket's QR code.</p>
                        @endif
                        @if(!empty($tier['next_release']) && $tier['next_release']['opens'])
                            <p class="eb-help-text" style="margin: 4px 0 0;">{{ $tier['next_release']['quantity'] }} more released {{ \Illuminate\Support\Carbon::createFromTimestamp($tier['next_release']['opens'])->setTimezone($event->timezone ?: config('app.timezone'))->format('M j, g:i A T') }}.</p>
                        @endif
                        @if(isset($holds[$tier['id']]))
                            <p class="eb-help-text" style="margin: 4px 0 0; color: var(--color-accent);">
                                {{ $holds[$tier['id']]['quantity'] }} held for you until {{ $holds[$tier['id']]['expires_at']->copy()->setTimezone($event->timezone ?: config('app.timezone'))->format('g:i A') }}{{ $holds[$tier['id']]['source'] === 'waitlist' ? ' (from the waitlist)' : '' }}.</p>
                        @endif
                        @if(($tier['sold_out'] ?? false) && $event->waitlist_enabled && $tier['sale_window'] === 'open' && !isset($holds[$tier['id']]))
                            @if($entry = ($waitlist[$tier['id']] ?? null))
                                <p class="eb-help-text" style="margin: 4px 0 0;">You're on the waitlist for {{ $entry->quantity }}.
                                    <button type="submit" form="leave-wl-{{ $entry->id }}" class="eb-btn eb-btn-ghost eb-btn-sm">Leave</button></p>
                            @else
                                <div class="eb-cluster" style="margin-top: 6px;">
                                    <label class="sr-only" for="wl-qty-{{ $tier['id'] }}">Tickets wanted</label>
                                    <input type="number" min="1" max="{{ $tier['max_per_order'] ?: 10 }}" value="1" id="wl-qty-{{ $tier['id'] }}" form="join-wl-{{ $tier['id'] }}" name="quantity" class="eb-input" style="width: 5rem;">
                                    <button type="submit" form="join-wl-{{ $tier['id'] }}" class="eb-btn eb-btn-secondary eb-btn-sm">Join the waitlist</button>
                                </div>
                            @endif
                        @endif
                    </div>
                    <x-quantity-control
                        :name="'tiers[' . $tier['id'] . ']'"
                        :value="old('tiers.' . $tier['id'], $cart['tiers'][$tier['id']] ?? 0)"
                        :max="$tier['max']"
                        :disabled="!$tier['on_sale']"
                        :label="'Number of ' . $tier['name'] . ' tickets'" />
                </div>
                @if($errors->has('tiers.' . $tier['id']))
                    <p class="eb-field-error" role="alert" style="margin: 6px 0 0;"><span>{{ $errors->first('tiers.' . $tier['id']) }}</span></p>
                @endif
            @endforeach
            @php $shownTierErrors = collect($tiers)->map(fn ($t) => 'tiers.' . $t['id'])->all(); @endphp
            @foreach($errors->keys() as $key)
                @if(str_starts_with($key, 'seats') || (str_starts_with($key, 'tiers.') && !in_array($key, $shownTierErrors, true)))
                    <x-alert type="error">{{ $errors->first($key) }}</x-alert>
                @endif
            @endforeach
        </section>

        @if($seatSelection ?? false)
            @include('checkout._seat-picker')
        @endif

        <div class="eb-checkout-selected-strip" data-selected-tickets-strip aria-live="polite" hidden>
            <span class="eb-text-label" style="display: block; margin-bottom: var(--space-2);">Selected tickets</span>
            <ul class="eb-checkout-selected-list" data-selected-tickets-list></ul>
            <template data-ticket-icon-template><span class="eb-option-thumb-icon eb-checkout-item-icon eb-checkout-item-icon--sm" aria-hidden="true"><x-icon name="ticket" :size="15" /></span></template>
        </div>

        <div class="eb-checkout-bar">
            <p class="eb-text-supporting eb-m-0">Prices are checked again before you pay.</p>
            <div class="eb-cluster" style="gap: var(--space-2);">
                @if(collect($steps ?? [])->contains(fn ($s) => ($s['label'] ?? '') === 'Food'))
                    <a href="{{ route('checkout.food', $event) }}" class="eb-btn eb-btn-ghost">Order food only →</a>
                @endif
                <button type="submit" class="eb-btn eb-btn-primary" data-track="checkout_step" data-step="tickets">Continue</button>
            </div>
        </div>
    </form>
    {{-- Waitlist forms sit outside the ticket form (no nested forms); their buttons point here with form="…". --}}
    @foreach($tiers as $tier)
        <form id="join-wl-{{ $tier['id'] }}" method="POST" action="{{ route('checkout.waitlist.join', $event) }}" hidden>@csrf<input type="hidden" name="tier_id" value="{{ $tier['id'] }}"></form>
    @endforeach
    @foreach(($waitlist ?? collect()) as $entry)
        <form id="leave-wl-{{ $entry->id }}" method="POST" action="{{ route('checkout.waitlist.leave', [$event, $entry->id]) }}" hidden>@csrf @method('DELETE')</form>
    @endforeach
    <p class="eb-help-text" style="text-align: center;">Tickets you choose are held for you for {{ $holdMinutes ?? 10 }} minutes while you finish your order.</p>
</div>
@once
<script nonce="{{ $cspNonce ?? '' }}">
    document.addEventListener('DOMContentLoaded', function () {
        var strip = document.querySelector('[data-selected-tickets-strip]');
        var list = document.querySelector('[data-selected-tickets-list]');
        var iconTpl = document.querySelector('template[data-ticket-icon-template]');
        if (!strip || !list) { return; }
        function syncSelectedTickets() {
            list.innerHTML = '';
            var total = 0;
            document.querySelectorAll('[data-ticket-tier-row]').forEach(function (row) {
                var input = row.querySelector('input[type="number"]');
                var n = parseInt((input && input.value) || '0', 10);
                row.classList.toggle('is-selected', n > 0);
                if (!isFinite(n) || n <= 0) { return; }
                total += n;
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
                    img.style.objectPosition = row.dataset.thumbPos || '50% 35%';
                    wrap.appendChild(img);
                    li.appendChild(wrap);
                } else if (iconTpl && iconTpl.content.firstElementChild) {
                    li.appendChild(iconTpl.content.firstElementChild.cloneNode(true));
                }
                var label = document.createElement('span');
                label.className = 'eb-checkout-selected-chip-label';
                label.textContent = n + ' × ' + (row.dataset.tierName || 'Ticket');
                li.appendChild(label);
                list.appendChild(li);
            });
            strip.hidden = total === 0;
        }
        document.addEventListener('input', function (e) {
            if (e.target && e.target.closest('[data-ticket-tier-row]')) { syncSelectedTickets(); }
        });
        document.addEventListener('change', function (e) {
            if (e.target && e.target.closest('[data-ticket-tier-row]')) { syncSelectedTickets(); }
        });
        syncSelectedTickets();
    });
</script>
@endonce
@endsection
