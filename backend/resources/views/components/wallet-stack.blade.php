{{--
    SwiftPieces-inspired WalletStack pass deck for EventBite customer profiles.
    Stacks bought passes with peeking header strips; tapping or keyboard-activating any pass unfolds its full face
    (artwork, purchased ticket & dish thumbnails, serial stub, and open/calendar actions) while tucking the rest.
    Never renders the live scannable admission QR code or raw token in listings.

    Props:
      entries        iterable of App\Models\Order (or App\Models\TicketTransfer when $transferred is true)
      id             optional unique DOM id prefix
      defaultLayout  'stack' | 'grid' (default: 'stack')
      transferred    bool (true when $entries are TicketTransfer records)
--}}
@props([
    'entries' => [],
    'id' => null,
    'defaultLayout' => 'stack',
    'transferred' => false,
])

@php
    $passEntries = collect($entries)
        ->filter(fn ($entry) => $transferred ? (bool) ($entry->order ?? null) : (bool) $entry)
        ->values();
    $stackId = $id ?: 'eb-wallet-stack-' . substr(md5((string) microtime(true) . random_int(1, 999999)), 0, 8);
    $layout = $defaultLayout === 'grid' ? 'grid' : 'stack';
@endphp

@if($passEntries->isNotEmpty())
<div {{ $attributes->merge(['class' => 'eb-wallet-stack-wrap']) }} id="{{ $stackId }}" data-wallet-stack data-layout="{{ $layout }}">
    @if($passEntries->count() > 1)
        <div class="eb-wallet-stack-toolbar">
            <p class="eb-wallet-stack-hint eb-m-0">
                <x-icon name="tickets" size="sm" />
                <span><strong>{{ $passEntries->count() }} {{ \Illuminate\Support\Str::plural('pass', $passEntries->count()) }}</strong> &middot; <span data-wallet-hint-text>Tap any pass header to bring it forward</span></span>
            </p>
            <div class="eb-wallet-view-toggle" role="group" aria-label="Pass display layout">
                <button type="button" class="eb-wallet-view-btn {{ $layout === 'stack' ? 'is-active' : '' }}" data-wallet-layout-btn="stack" aria-pressed="{{ $layout === 'stack' ? 'true' : 'false' }}">
                    <x-icon name="ticket" size="sm" />
                    <span>Wallet stack</span>
                </button>
                <button type="button" class="eb-wallet-view-btn {{ $layout === 'grid' ? 'is-active' : '' }}" data-wallet-layout-btn="grid" aria-pressed="{{ $layout === 'grid' ? 'true' : 'false' }}">
                    <x-icon name="dashboard" size="sm" />
                    <span>Grid</span>
                </button>
            </div>
        </div>
    @endif

    <div class="eb-wallet-stack-deck" role="list">
        @foreach($passEntries as $idx => $entry)
            @php
                /** @var \App\Models\TicketTransfer|null $transfer */
                $transfer = $transferred ? $entry : null;
                /** @var \App\Models\Order $order */
                $order = $transferred ? $entry->order : $entry;
                $event = $order->event;
                $state = $transfer ? 'transferred' : \App\Support\TicketLifecycle::stateOf($order);
                $theme = \App\Support\TicketTheme::for($event);
                $tz = $event?->timezone ?: 'America/New_York';
                $settled = in_array((string) $order->status, ['paid', 'partially_refunded'], true);

                [$stamp, $stampClass] = match ($state) {
                    'past' => ['Keepsake', 'is-keepsake'],
                    'active' => [$order->checked_in_at ? 'Checked in' : 'Ready for entry', 'is-active'],
                    'upcoming' => ['Awaiting payment', 'is-pending'],
                    'refunded' => ['Refunded', 'is-void'],
                    'cancelled' => [$order->token_revoked_at ? 'Revoked' : \Illuminate\Support\Str::headline((string) $order->status), 'is-void'],
                    'transferred' => ['Transferred', 'is-void'],
                    default => ['Ticket', ''],
                };

                $when = $event
                    ? collect([\App\Services\ReceiptService::eventDate($event), \App\Services\ReceiptService::eventTime($event)])->filter()->implode(' · ')
                    : ($order->event?->date_str ?? '');
                $where = $event ? collect([$event->venue_name, $event->city])->filter()->implode(', ') : '';
                $href = $transfer ? null : route('tickets.show', $order);
                $cover = $event?->coverImage();
                $isPhotoCover = $event && ($event->hasFlyer() || ($cover?->illustrative ?? false));
                $flyerThumb = ($event && $event->hasFlyer()) ? $cover : null;

                $orderLines = $order->relationLoaded('items')
                    ? $order->items->reject(fn ($i) => $i->line_type === \App\Models\OrderItem::COMPONENT)->values()
                    : collect();
                $ticketLines = $orderLines->filter(fn ($i) => $i->line_type === \App\Models\OrderItem::TICKET || $i->category === 'Tickets' || (!$i->menu_item_id && $i->ticket_tier_id));
                $summaryCategory = $ticketLines->isNotEmpty()
                    ? $ticketLines->map(fn ($i) => ($i->quantity > 1 ? $i->quantity . ' × ' : '') . $i->name)->join(' · ')
                    : ($orderLines->isNotEmpty() ? 'Food pre-order (' . (int) $orderLines->sum('quantity') . ' ' . \Illuminate\Support\Str::plural('item', (int) $orderLines->sum('quantity')) . ')' : 'Event pass');

                $tierDesign = [];
                if ($event && is_array($event->ticket_tiers) && $ticketLines->isNotEmpty()) {
                    $tierDesign = collect($event->ticket_tiers)->firstWhere('id', $ticketLines->first()?->ticket_tier_id) ?? [];
                }

                $isExpanded = $layout === 'grid' || $passEntries->count() === 1;
                $bodyId = $stackId . '-pass-face-' . $idx;
            @endphp

            <article role="listitem"
                class="eb-wallet-pass {{ $theme->cssClass() }} {{ $stampClass }} {{ $isExpanded ? 'is-expanded' : '' }}"
                style="--stack-index: {{ $idx }}; {{ $theme->style() }}"
                data-wallet-pass
                data-state="{{ $state }}"
                data-theme="{{ $theme->key }}"
                @if(!empty($tierDesign['designStyle'])) data-design="{{ $tierDesign['designStyle'] }}" @endif
                @if(!empty($tierDesign['accentColor'])) data-accent="{{ $tierDesign['accentColor'] }}" @endif>

                {{-- Always-visible Wallet Pass Header Strip (SwiftPieces WalletStack peek bar) --}}
                <button type="button"
                    class="eb-wallet-pass-trigger"
                    data-wallet-pass-toggle
                    aria-expanded="{{ $isExpanded ? 'true' : 'false' }}"
                    aria-controls="{{ $bodyId }}">
                    <span class="eb-wallet-pass-peek-media" aria-hidden="true">
                        @if($cover)
                            <x-responsive-image :image="$cover" sizes="48px" alt="" class="eb-checkout-item-thumb"
                                :fit="$isPhotoCover ? 'cover' : 'contain'"
                                :style="$isPhotoCover ? ('object-position:' . e($event->flyer_position ?: '50% 35%')) : 'object-fit: cover;'" />
                        @else
                            <span class="eb-option-thumb-icon eb-checkout-item-icon"><x-icon name="ticket" :size="18" /></span>
                        @endif
                    </span>

                    <span class="eb-wallet-pass-peek-copy">
                        <span class="eb-wallet-pass-peek-title">{{ $event?->title ?? 'Your order' }}</span>
                        <span class="eb-wallet-pass-peek-sub">
                            {{ $summaryCategory }}@if(!$transfer && $order->ticket_code) &middot; <span class="eb-wallet-pass-peek-code">{{ $order->ticket_code }}</span>@endif @if($when !== '') &middot; {{ $when }}@endif
                        </span>
                    </span>

                    <span class="eb-wallet-pass-peek-end">
                        <span class="eb-wallet-pass-stamp">{{ $stamp }}</span>
                        <span class="eb-wallet-pass-chevron" aria-hidden="true">
                            <x-icon name="chevron-down" size="sm" />
                        </span>
                    </span>
                </button>

                {{-- Unfolding Full Pass Face --}}
                <div class="eb-wallet-pass-collapse" id="{{ $bodyId }}">
                    <div class="eb-wallet-pass-face">
                        @if($cover)
                            <div class="eb-wallet-pass-art">
                                @unless($isPhotoCover)
                                    <img src="{{ $cover->src }}" alt="" aria-hidden="true" class="eb-ticket-head-backdrop" width="{{ $cover->width ?? 1200 }}" height="{{ $cover->height ?? 675 }}" loading="lazy" decoding="async">
                                @endunless
                                <x-responsive-image
                                    :image="$cover"
                                    alt=""
                                    sizes="(min-width: 768px) 540px, 94vw"
                                    :fit="$isPhotoCover ? 'cover' : 'contain'"
                                    :style="$isPhotoCover ? ('object-position:' . e($event->flyer_position ?: '50% 35%')) : 'object-fit: contain;'" />
                                <div class="eb-event-card-scrim"></div>
                                <x-image-label :image="$cover" corner="top-right" />
                                <span class="eb-wallet-pass-kicker">{{ $theme->label }}</span>
                            </div>
                        @endif

                        <div class="eb-wallet-pass-details">
                            <div class="eb-wallet-pass-meta-grid">
                                @if($when !== '')
                                    <div class="eb-wallet-pass-meta-item">
                                        <span class="eb-ticket-meta-label"><x-icon name="calendar" size="sm" /> Date &amp; Time</span>
                                        <span class="eb-ticket-meta-val">{{ $when }}</span>
                                    </div>
                                @endif
                                @if($where !== '')
                                    <div class="eb-wallet-pass-meta-item">
                                        <span class="eb-ticket-meta-label"><x-icon name="map-pin" size="sm" /> Venue</span>
                                        <span class="eb-ticket-meta-val">{{ $where }}</span>
                                    </div>
                                @endif
                            </div>

                            {{-- Purchased Items Visual Reminder Strip --}}
                            @if($orderLines->isNotEmpty())
                                <div class="eb-wallet-pass-items">
                                    <span class="eb-text-label eb-wallet-pass-items-heading">Purchased on this pass</span>
                                    <ul class="eb-checkout-selected-list">
                                        @foreach($orderLines as $lineItem)
                                            @php
                                                $isTicket = $lineItem->line_type === \App\Models\OrderItem::TICKET || $lineItem->category === 'Tickets' || (!$lineItem->menu_item_id && $lineItem->ticket_tier_id);
                                                $lineImg = $isTicket ? $flyerThumb : $lineItem->menuItem?->responsiveImage();
                                                $lineIcon = $isTicket
                                                    ? 'ticket'
                                                    : ($lineItem->menuItem ? \App\Support\ImageSubjects::menuFallback($lineItem->menuItem)['icon'] : 'utensils');
                                            @endphp
                                            <li class="eb-checkout-selected-chip">
                                                @if($lineImg)
                                                    <span class="eb-checkout-item-media eb-checkout-item-media--sm" aria-hidden="true">
                                                        <x-responsive-image :image="$lineImg" sizes="36px" alt="" class="eb-checkout-item-thumb" />
                                                    </span>
                                                @else
                                                    <span class="eb-option-thumb-icon eb-checkout-item-icon eb-checkout-item-icon--sm" aria-hidden="true">
                                                        <x-icon :name="$lineIcon" :size="15" />
                                                    </span>
                                                @endif
                                                <span class="eb-checkout-selected-chip-label">{{ $lineItem->quantity }} &times; {{ $lineItem->name }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif

                            <div class="eb-ticket-card-tear" aria-hidden="true">
                                <span class="eb-ticket-notch eb-ticket-notch-left"></span>
                                <span class="eb-ticket-notch eb-ticket-notch-right"></span>
                            </div>

                            <dl class="eb-wallet-pass-stub">
                                <div>
                                    <dt class="eb-text-label">{{ $transfer ? 'Transferred to' : 'Pass code' }}</dt>
                                    <dd class="eb-m-0">
                                        @if($transfer)
                                            <span class="eb-help-text">{{ \App\Services\CredentialMaskingService::maskEmail((string) $transfer->to_email) }}{{ $transfer->accepted_at ? ' · ' . $transfer->accepted_at->copy()->setTimezone($tz)->format('M j, Y') : '' }}</span>
                                        @else
                                            <span class="eb-text-ticket-code eb-ticket-card-code">{{ $order->ticket_code }}</span>
                                        @endif
                                    </dd>
                                </div>
                                <div>
                                    <dt class="eb-text-label">Total</dt>
                                    <dd class="eb-text-price eb-m-0" style="font-size: 0.98rem;">{{ \App\Support\Money::format($order->total_amount, $order->currency) }}</dd>
                                </div>
                                @if(!empty($order->pickup_number))
                                    <div>
                                        <dt class="eb-text-label">Food pickup</dt>
                                        <dd class="eb-m-0" style="font-family: var(--font-mono); font-weight: 700; color: var(--color-accent);">#{{ ltrim((string) $order->pickup_number, '#') }}</dd>
                                    </div>
                                @else
                                    <div>
                                        <dt class="eb-text-label">Payment</dt>
                                        <dd class="eb-m-0" style="font-size: 0.82rem; font-weight: 600; color: var(--color-text-secondary);">{{ \App\Support\PaymentStatusPresenter::methodLabel($order->method) }}</dd>
                                    </div>
                                @endif
                            </dl>

                            @if($href)
                                <div class="eb-wallet-pass-actions">
                                    <a href="{{ $href }}" class="eb-btn eb-btn-primary eb-btn-sm" aria-label="{{ $stamp }}: {{ $event?->title ?? 'Your order' }}">
                                        <x-icon :name="$state === 'past' ? 'star' : 'qr'" size="sm" />
                                        <span>{{ $state === 'past' ? 'View keepsake' : ($settled ? 'Open pass & QR' : 'View order & pay') }}</span>
                                    </a>
                                    @if($event && in_array($state, ['active', 'upcoming'], true))
                                        <a href="{{ route('tickets.calendar', $order) }}" class="eb-btn eb-btn-secondary eb-btn-sm">
                                            <x-icon name="calendar" size="sm" />
                                            <span>Add to calendar</span>
                                        </a>
                                    @endif
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            </article>
        @endforeach
    </div>
</div>

@once
    @push('scripts')
        <script nonce="{{ $cspNonce ?? '' }}" src="@vasset('js/wallet-stack.js')" defer></script>
    @endpush
@endonce
@endif
