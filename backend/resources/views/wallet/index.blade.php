@extends('layouts.app')

@section('title', 'My wallet — EventBite')
@section('page-title', 'My wallet')

@section('content')
@php
    $settled = ['paid', 'partially_refunded', 'confirmed'];
    $dead = ['refunded', 'cancelled', 'rejected', 'expired'];
    $ticketQty = fn ($o) => $o->items->whereNotNull('ticket_tier_id')->sum('quantity');
@endphp
<div class="eb-stack" style="gap: var(--layout-section-gap);">
    <x-page-header title="My wallet" description="Everything you hold in one place — tickets, food orders, receipts, rewards and reservations." />

    {{-- Rewards summary --}}
    <section class="eb-panel card" aria-labelledby="rewards-heading">
        <div class="eb-card-header card-header"><div><h2 id="rewards-heading" class="eb-card-title card-title">Rewards</h2></div>
            <x-button variant="secondary" size="sm" :href="route('attendee.rewards')">Rewards hub</x-button></div>
        <div class="eb-grid-3">
            <x-metric-card label="Points balance" :value="$points?->points_balance ?? 0" />
            <x-metric-card label="Lifetime points" :value="$points?->lifetime_points ?? 0" />
            <x-metric-card label="Redemptions" :value="$redemptions->count()" />
        </div>
        @if($redemptions->isNotEmpty())
            <x-data-table caption="Recent reward redemptions" :columns="['Reward', 'Points', 'Status', 'When']">
                @foreach($redemptions as $r)
                    <tr><td>{{ $r->reward?->name ?? 'Reward' }}</td><td>{{ $r->points_spent }}</td><td>{{ ucfirst($r->status) }}</td><td>{{ $r->redeemed_at?->diffForHumans() }}</td></tr>
                @endforeach
            </x-data-table>
        @endif
    </section>

    {{-- Membership / season passes --}}
    @if($passes->isNotEmpty())
    <section class="eb-panel card" aria-labelledby="passes-heading">
        <div class="eb-card-header card-header"><div><h2 id="passes-heading" class="eb-card-title card-title">Passes</h2>
        <p class="eb-card-subtitle card-subtitle">Membership and season passes — admit once per covered event.</p></div></div>
        <x-data-table caption="Event passes" :columns="['Pass', 'Validity', 'Status', '']">
            @foreach($passes as $pu)
                <tr>
                    <td>{{ $pu->product?->name }}</td>
                    <td>{{ $pu->product?->valid_from?->format('M j, Y') }} – {{ $pu->product?->valid_until?->format('M j, Y') }}</td>
                    <td><span class="eb-badge {{ $pu->status === 'active' ? 'eb-badge-success' : 'eb-badge-danger' }}">{{ ucfirst($pu->status) }}</span></td>
                    <td><x-button variant="secondary" size="sm" :href="route('passes.show', $pu->id)">Open pass</x-button></td>
                </tr>
            @endforeach
        </x-data-table>
    </section>
    @endif

    {{-- Upcoming tickets --}}
    <section class="eb-panel card" aria-labelledby="tickets-heading">
        <div class="eb-card-header card-header"><div><h2 id="tickets-heading" class="eb-card-title card-title">Upcoming tickets</h2>
        <p class="eb-card-subtitle card-subtitle">Paid and active passes for events that haven't ended yet — tap any pass in the stack to unfold its details.</p></div></div>
        @if($upcoming->isNotEmpty())
            <x-wallet-stack :entries="$upcoming" id="universal-wallet-upcoming-stack" />
            @if($upcoming->contains(fn ($o) => $ticketQty($o) === 0))
                <p class="eb-help-text eb-mt-2">Some upcoming orders are food-only — see Food orders below.</p>
            @endif
        @else
            <x-empty-state icon="ticket" title="No upcoming tickets" description="Tickets you buy will appear here." />
        @endif
    </section>

    {{-- Food orders & pickup reservations --}}
    <section class="eb-panel card" aria-labelledby="food-heading">
        <div class="eb-card-header card-header"><div><h2 id="food-heading" class="eb-card-title card-title">Food orders &amp; pickup</h2>
        <p class="eb-card-subtitle card-subtitle">What you ordered, what's been handed over, and your pickup window.</p></div></div>
        <x-data-table caption="Food orders" :columns="['Item', 'Event', 'Qty', 'Collected', 'Pickup', 'Order']">
            @forelse($foodLines as $line)
                @php
                    $o = $line['order'];
                    $i = $line['item'];
                    $wImg = $i->menuItem?->responsiveImage();
                    $wIcon = $i->menuItem ? \App\Support\ImageSubjects::menuFallback($i->menuItem)['icon'] : 'utensils';
                @endphp
                <tr>
                    <td>
                        <div class="eb-cluster" style="gap: 8px; align-items: center; flex-wrap: nowrap;">
                            @if($wImg)
                                <span class="eb-checkout-item-media eb-checkout-item-media--sm" aria-hidden="true">
                                    <x-responsive-image :image="$wImg" sizes="36px" alt="" class="eb-checkout-item-thumb" />
                                </span>
                            @else
                                <span class="eb-option-thumb-icon eb-checkout-item-icon eb-checkout-item-icon--sm" aria-hidden="true">
                                    <x-icon :name="$wIcon" :size="15" />
                                </span>
                            @endif
                            <span>{{ $i->name }}</span>
                        </div>
                    </td>
                    <td>{{ $o->event?->title ?? 'Event' }}</td>
                    <td>{{ $i->quantity }}</td>
                    <td>{{ $i->collected_quantity }}/{{ $i->quantity }}</td>
                    <td>{{ $o->pickup_number ? '#'.$o->pickup_number : '—' }}</td>
                    <td><x-button variant="ghost" size="sm" :href="route('tickets.show', $o->id)">Track</x-button></td>
                </tr>
            @empty
                <tr><td colspan="6"><x-empty-state icon="food" title="No food orders" description="Food you order with tickets will show here with pickup details." /></td></tr>
            @endforelse
        </x-data-table>
    </section>

    {{-- Receipts --}}
    <section class="eb-panel card" aria-labelledby="receipts-heading">
        <div class="eb-card-header card-header"><div><h2 id="receipts-heading" class="eb-card-title card-title">Receipts</h2>
        <p class="eb-card-subtitle card-subtitle">Settled payments only — pending orders appear once payment confirms.</p></div></div>
        <x-data-table caption="Payment receipts" :columns="['Order', 'Event', 'Method', 'Reference', 'Total', 'Date', 'Invoice']">
            @forelse($receipts as $o)
                <tr>
                    <td>{{ $o->order_number }}</td>
                    <td>{{ $o->event?->title ?? 'Event' }}</td>
                    <td>{{ ucfirst($o->method) }}</td>
                    <td class="eb-help-text">{{ $o->payment_reference ?: '—' }}</td>
                    <td>{{ $o->currency }} {{ number_format(((float) $o->total_amount), 2) }}</td>
                    <td>{{ $o->created_at->format('M j, Y') }}</td>
                    <td>
                        <div class="eb-cluster" style="gap: 6px; flex-wrap: nowrap;">
                            <x-button variant="ghost" size="sm" :href="route('tickets.invoice', $o->id)">View</x-button>
                            <x-button variant="secondary" size="sm" :href="route('tickets.invoice', ['order' => $o->id, 'format' => 'pdf'])">PDF</x-button>
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="7"><x-empty-state icon="receipt" title="No receipts yet" description="Confirmed payments generate receipts here." /></td></tr>
            @endforelse
        </x-data-table>
    </section>

    {{-- Waitlist --}}
    @if($waitlist->isNotEmpty())
    <section class="eb-panel card" aria-labelledby="waitlist-heading">
        <div class="eb-card-header card-header"><div><h2 id="waitlist-heading" class="eb-card-title card-title">Waitlist</h2>
        <p class="eb-card-subtitle card-subtitle">Offers are held for a limited time — accept through checkout before they expire.</p></div></div>
        <x-data-table caption="Waitlist entries" :columns="['Event', 'Status', 'Offer expires', '']">
            @foreach($waitlist as $w)
                <tr>
                    <td>{{ $w->event?->title ?? 'Event' }}</td>
                    <td><span class="eb-badge {{ $w->status === 'offered' ? 'eb-badge-warning' : 'eb-badge-info' }}">{{ ucfirst($w->status) }}</span></td>
                    <td>{{ $w->offer_expires_at?->diffForHumans() ?? '—' }}</td>
                    <td>@if($w->status === 'offered')<x-button variant="primary" size="sm" :href="route('events.show', $w->event_id)">Claim</x-button>@endif</td>
                </tr>
            @endforeach
        </x-data-table>
    </section>
    @endif

    {{-- Past tickets (keepsakes) --}}
    <section class="eb-panel card" aria-labelledby="past-heading">
        <div class="eb-card-header card-header"><div><h2 id="past-heading" class="eb-card-title card-title">Past events</h2>
        <p class="eb-card-subtitle card-subtitle">Keepsakes from events you've attended — they no longer admit anyone.</p></div></div>
        @if($past->isNotEmpty())
            <x-wallet-stack :entries="$past" id="universal-wallet-past-stack" />
        @else
            <x-empty-state icon="events" title="No past events yet" />
        @endif
    </section>
</div>
@endsection
