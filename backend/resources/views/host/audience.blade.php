@extends('layouts.app')

@section('title', 'Audience intelligence — EventBite')
@section('page-title', 'Audience intelligence')

@section('content')
@php
    $segmentBadge = fn (string $s) => match ($s) {
        'VIP' => 'eb-badge-success', 'Regular' => 'eb-badge-info', 'Lapsed' => 'eb-badge-warning', default => 'eb-badge-neutral',
    };
    $fmtSpend = fn (array $spend) => collect($spend)->map(fn ($minor, $cur) => \App\Support\Money::formatMinor($minor, $cur))->implode(' · ');
@endphp
<div class="eb-stack" style="gap: var(--layout-section-gap);">
    <x-page-header title="Audience intelligence"
                   description="Who your customers are, which events bring them back, and what sells — computed from real orders across your events. Guest checkouts count toward event, tier and food figures but not per-person rows.">
        <x-button variant="secondary" size="sm" :href="route('host.dashboard')">Back to dashboard</x-button>
    </x-page-header>

    <div class="eb-grid-4">
        <x-metric-card label="Customers" :value="$kpis['customers']" note="Registered buyers across your events" />
        <x-metric-card label="Repeat customers" :value="$kpis['repeat_customers']" note="Bought from more than one of your events" />
        <x-metric-card label="VIPs" :value="$kpis['vip']" note="5+ orders — your most valuable regulars" />
        <x-metric-card label="Lapsed" :value="$kpis['lapsed']" note="No order in the last 180 days" />
    </div>

    <section class="eb-panel card" aria-labelledby="segments-heading">
        <div class="eb-card-header card-header">
            <div><h2 id="segments-heading" class="eb-card-title card-title">Customer segments</h2>
            <p class="eb-card-subtitle card-subtitle">Derived from order count, event spread and recency — {{ $kpis['avg_orders'] }} avg orders per customer.</p></div>
            <div class="eb-cluster" style="gap: var(--space-2);">
                @foreach(['VIP' => 'VIP', 'Regular' => 'Regular', 'New' => 'New', 'Lapsed' => 'Lapsed'] as $seg => $lbl)
                    <span class="eb-badge {{ $segmentBadge($seg) }}">{{ $lbl }}: {{ $segmentCounts[$seg] ?? 0 }}</span>
                @endforeach
            </div>
        </div>
        <x-data-table caption="Customers by segment" :columns="['Customer', 'Segment', ['label' => 'Orders', 'numeric' => true], ['label' => 'Events', 'numeric' => true], ['label' => 'Lifetime points', 'numeric' => true], 'Spend', 'Last order', ['label' => 'Profile', 'numeric' => true]]">
            @forelse($customers as $c)
                <tr>
                    <td><div class="eb-fw-7">{{ $c['name'] }}</div><div class="eb-help-text">{{ $c['email'] }}</div></td>
                    <td><span class="eb-badge {{ $segmentBadge($c['segment']) }}">{{ $c['segment'] }}</span></td>
                    <td class="eb-table-num">{{ $c['orders'] }}</td>
                    <td class="eb-table-num">{{ $c['events'] }}</td>
                    <td class="eb-table-num">{{ $c['lifetime_points'] }}</td>
                    <td>{{ $fmtSpend($c['spend']) }}</td>
                    <td class="eb-help-text">{{ $c['last_order']?->diffForHumans() }}</td>
                    <td class="eb-table-num"><a class="eb-btn eb-btn-ghost eb-btn-sm" href="{{ route('host.audience.customer', $c['user_id']) }}">View</a></td>
                </tr>
            @empty
                <tr><td colspan="8"><x-empty-state icon="users" title="No customer data yet" description="Customer segments appear once attendees place orders at your events." /></td></tr>
            @endforelse
        </x-data-table>
        @if($customers->count() >= 100)<p class="eb-help-text">Showing the top 100 customers by segment and activity.</p>@endif
    </section>

    <div class="eb-grid-2">
        <section class="eb-panel card" aria-labelledby="repeat-heading">
            <div class="eb-card-header card-header"><div><h2 id="repeat-heading" class="eb-card-title card-title">Events that bring customers back</h2>
            <p class="eb-card-subtitle card-subtitle">Share of each event's buyers who also bought from another one of your events.</p></div></div>
            <x-data-table caption="Repeat customer rate by event" :columns="['Event', ['label' => 'Buyers', 'numeric' => true], ['label' => 'Repeat', 'numeric' => true], ['label' => 'Rate', 'numeric' => true]]">
                @forelse($repeatShare as $r)
                    <tr><td>{{ $r['title'] }}</td><td class="eb-table-num">{{ $r['customers'] }}</td><td class="eb-table-num">{{ $r['repeat'] }}</td><td class="eb-table-num">{{ $r['rate'] }}%</td></tr>
                @empty
                    <tr><td colspan="4"><x-empty-state icon="calendar" title="Not enough data" description="Repeat rates appear once customers buy from multiple events." /></td></tr>
                @endforelse
            </x-data-table>
        </section>

        <section class="eb-panel card" aria-labelledby="categories-heading">
            <div class="eb-card-header card-header"><div><h2 id="categories-heading" class="eb-card-title card-title">Category appeal</h2>
            <p class="eb-card-subtitle card-subtitle">Orders and unique customers by event category.</p></div></div>
            <x-data-table caption="Orders by category" :columns="['Category', ['label' => 'Orders', 'numeric' => true], ['label' => 'Customers', 'numeric' => true]]">
                @forelse($categoryStats as $s)
                    <tr><td>{{ $s['category'] }}</td><td class="eb-table-num">{{ $s['orders'] }}</td><td class="eb-table-num">{{ $s['customers'] }}</td></tr>
                @empty
                    <tr><td colspan="3"><x-empty-state icon="tag" title="No orders yet" description="Category performance appears with your first sales." /></td></tr>
                @endforelse
            </x-data-table>
        </section>
    </div>

    <div class="eb-grid-2">
        <section class="eb-panel card" aria-labelledby="tiers-heading">
            <div class="eb-card-header card-header"><div><h2 id="tiers-heading" class="eb-card-title card-title">Best-selling ticket types</h2>
            <p class="eb-card-subtitle card-subtitle">Units sold per ticket tier across settled orders.</p></div></div>
            <x-data-table caption="Top ticket tiers" :columns="['Tier', ['label' => 'Sold', 'numeric' => true], ['label' => 'Revenue', 'numeric' => true]]">
                @forelse($topTiers as $t)
                    <tr><td>{{ $t['name'] }}</td><td class="eb-table-num">{{ $t['units'] }}</td><td class="eb-table-num">{{ \App\Support\Money::formatMinor($t['revenue_minor'], 'USD') }}</td></tr>
                @empty
                    <tr><td colspan="3"><x-empty-state icon="tickets" title="No ticket sales yet" description="Tier sales appear once tickets are purchased." /></td></tr>
                @endforelse
            </x-data-table>
        </section>

        <section class="eb-panel card" aria-labelledby="food-heading">
            <div class="eb-card-header card-header"><div><h2 id="food-heading" class="eb-card-title card-title">Most popular food</h2>
            <p class="eb-card-subtitle card-subtitle">Units sold per menu item across settled orders.</p></div></div>
            <x-data-table caption="Top food items" :columns="['Item', ['label' => 'Sold', 'numeric' => true], ['label' => 'Revenue', 'numeric' => true]]">
                @forelse($topFood as $f)
                    <tr><td>{{ $f['name'] }}</td><td class="eb-table-num">{{ $f['units'] }}</td><td class="eb-table-num">{{ \App\Support\Money::formatMinor($f['revenue_minor'], 'USD') }}</td></tr>
                @empty
                    <tr><td colspan="3"><x-empty-state icon="utensils" title="No food sales yet" description="Food popularity appears once guests order." /></td></tr>
                @endforelse
            </x-data-table>
        </section>
    </div>

    <div class="eb-grid-2">
        <section class="eb-panel card" aria-labelledby="promo-heading">
            <div class="eb-card-header card-header"><div><h2 id="promo-heading" class="eb-card-title card-title">Promotion performance</h2>
            <p class="eb-card-subtitle card-subtitle">Discount codes by redemption count and total discount given.</p></div></div>
            <x-data-table caption="Discount code performance" :columns="['Code', 'Type', ['label' => 'Redemptions', 'numeric' => true], ['label' => 'Discount given', 'numeric' => true]]">
                @forelse($promotions as $p)
                    <tr><td><code>{{ $p['code'] }}</code></td><td>{{ ucfirst($p['kind']) }}</td><td class="eb-table-num">{{ $p['redemptions'] }}</td><td class="eb-table-num">{{ \App\Support\Money::formatMinor($p['discount_minor'], 'USD') }}</td></tr>
                @empty
                    <tr><td colspan="4"><x-empty-state icon="tag" title="No promotions redeemed yet" description="Create discount codes in ticketing settings and their performance appears here." /></td></tr>
                @endforelse
            </x-data-table>
        </section>
    </div>

    <p class="eb-help-text">Segments are computed from purchase history only. Marketing messages sent to these customers always respect their notification preferences — this page never sends anything. Guest-checkout buyers appear in event, tier, food and promotion totals but not in the customer table.</p>
</div>
@endsection
