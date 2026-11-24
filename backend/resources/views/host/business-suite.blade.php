@extends('layouts.app')

@section('title', 'Business Suite — EventBite')
@section('page-title', 'Business Suite')

@section('content')
<div class="eb-stack" style="gap: var(--layout-section-gap);">
    <x-page-header title="Business Suite" badge="For professional organizers"
                   description="Portfolio-level business management across all your events — analytics, CRM, vendors, inventory, marketing and AI.">
        <x-button variant="secondary" size="sm" :href="route('host.dashboard')">Dashboard</x-button>
        <x-button variant="secondary" size="sm" :href="route('host.audience')">Audience</x-button>
    </x-page-header>

    @if(session('status'))<x-alert type="success">{{ session('status') }}</x-alert>@endif

    @if(!$enabled)
        {{-- Upgrade / enable panel --}}
        <section class="eb-panel card">
            <div class="eb-card-header card-header"><div>
                <h2 class="eb-card-title card-title">Unlock Business Suite</h2>
                <p class="eb-card-subtitle card-subtitle">One workspace for the business of events — not just tickets.</p>
            </div></div>
            <div class="eb-grid-3" style="gap: var(--space-4); margin-bottom: var(--space-4);">
                @foreach([
                    ['chart', 'Business Analytics', 'Revenue, expenses and profitability across every event.'],
                    ['users', 'Customer CRM', 'Attendees, loyalty and relationships that compound.'],
                    ['truck', 'Vendor Management', 'Applications, contracts, documents and payments.'],
                    ['package', 'Inventory', 'Food stock, ingredients, fulfillment and waste.'],
                    ['message', 'Marketing', 'Campaigns, referrals and promotions.'],
                    ['sparkles', 'AI Assistant', 'Planning and business intelligence, explained.'],
                ] as [$icon, $title, $desc])
                    <div class="eb-panel" style="padding: var(--space-4);">
                        <x-icon :name="$icon" size="lg" />
                        <h3 class="eb-text-section-title" style="margin: var(--space-2) 0 var(--space-1);">{{ $title }}</h3>
                        <p class="eb-text-supporting eb-m-0">{{ $desc }}</p>
                    </div>
                @endforeach
            </div>
            @if($availableOrganizers->isNotEmpty())
                <form method="POST" action="{{ route('host.business.enable') }}" class="eb-cluster" style="gap: var(--space-2);">
                    @csrf
                    <select name="organizer_id" class="eb-select" required aria-label="Organization">
                        @foreach($availableOrganizers as $org)
                            <option value="{{ $org->id }}">{{ $org->name }}</option>
                        @endforeach
                    </select>
                    <button class="eb-btn eb-btn-primary" type="submit">Enable Business Suite</button>
                </form>
                <p class="eb-help-text eb-mt-2">Self-serve for now — subscription billing will attach to this entitlement.</p>
            @else
                <x-empty-state icon="key" title="No organization to upgrade" description="Create or join an organization first, then enable Business Suite." />
            @endif
        </section>
    @else
        {{-- Portfolio stats --}}
        <div class="eb-grid-4">
            <x-metric-card label="Events" :value="$stats['events']" :note="$stats['upcoming_events'].' upcoming'" />
            <x-metric-card label="Settled orders" :value="$stats['orders']" />
            <x-metric-card label="Customers" :value="$stats['customers']" note="Accounts with purchases" />
            <x-metric-card label="Open incidents" :value="$stats['open_incidents']" note="Across all events" />
        </div>

        <div class="eb-grid-2">
            <x-metric-card label="Pending payments" :value="$stats['pending_payments']" note="Awaiting verification" />
            <x-metric-card label="Low-stock ingredients" :value="$stats['low_stock']" note="Below reorder threshold" />
            <x-metric-card label="Approved vendors" :value="$stats['vendors']" />
            <x-metric-card label="Suite organizers" :value="$organizers->count()" :note="$organizers->pluck('name')->implode(', ')" />
        </div>

        {{-- Revenue vs expenses per currency --}}
        <section class="eb-panel card" aria-labelledby="finance-heading">
            <div class="eb-card-header card-header"><div><h2 id="finance-heading" class="eb-card-title card-title">Portfolio P&amp;L</h2>
            <p class="eb-card-subtitle card-subtitle">Settled revenue net of refunds, minus recorded expenses — per currency, never mixed.</p></div></div>
            <x-data-table caption="Revenue and expenses by currency" :columns="['Currency', 'Net revenue', 'Expenses', 'Net position']">
                @php $currencies = $stats['revenue']->pluck('currency')->merge($stats['expenses']->pluck('currency'))->unique(); @endphp
                @forelse($currencies as $cur)
                    @php
                        $rev = (int) ($stats['revenue']->firstWhere('currency', $cur)->net_minor ?? 0);
                        $exp = (int) ($stats['expenses']->firstWhere('currency', $cur)->total_minor ?? 0);
                    @endphp
                    <tr>
                        <td><strong>{{ $cur }}</strong></td>
                        <td>{{ number_format($rev / 100, 2) }}</td>
                        <td>{{ number_format($exp / 100, 2) }}</td>
                        <td style="{{ $rev - $exp < 0 ? 'color: var(--color-danger-text, #dc2626);' : '' }}"><strong>{{ number_format(($rev - $exp) / 100, 2) }}</strong></td>
                    </tr>
                @empty
                    <tr><td colspan="4"><x-empty-state icon="chart" title="No settled revenue yet" description="Confirmed orders will appear here per currency." /></td></tr>
                @endforelse
            </x-data-table>
        </section>

        {{-- Top events --}}
        @if($topEvents->isNotEmpty())
        <section class="eb-panel card" aria-labelledby="topevents-heading">
            <div class="eb-card-header card-header"><div><h2 id="topevents-heading" class="eb-card-title card-title">Top events by revenue</h2></div></div>
            <x-data-table caption="Top events" :columns="['Event', 'Orders', 'Net revenue']">
                @foreach($topEvents as $e)
                    <tr>
                        <td>{{ $e->title }}</td>
                        <td>{{ $e->orders }}</td>
                        <td>{{ $e->currency }} {{ number_format(((int) $e->net_minor) / 100, 2) }}</td>
                    </tr>
                @endforeach
            </x-data-table>
        </section>
        @endif

        {{-- Module cards --}}
        <section aria-labelledby="modules-heading">
            <h2 id="modules-heading" class="eb-text-section-title eb-mb-3">Your toolkit</h2>
            <div class="eb-grid-3" style="gap: var(--space-4);">
                @foreach([
                    ['chart', 'Business Analytics', 'Per-event finances, P&L, insights and reports.', null, null],
                    ['users', 'Customer CRM', 'Audience intelligence, segments and customer drilldowns.', 'host.audience', 'Open audience'],
                    ['truck', 'Vendor Management', 'Applications, contracts, documents and payouts.', null, null],
                    ['package', 'Inventory', 'Ingredients, stock ledger, waste and demand forecasts.', null, null],
                    ['message', 'Marketing', 'Live feed, announcements, referrals and rewards.', null, null],
                    ['sparkles', 'AI Assistant', 'Co-pilot, forecasts and operational analysis.', 'host.ai-copilot', 'Open assistant'],
                ] as [$icon, $title, $desc, $routeName, $cta])
                    <div class="eb-panel card" style="padding: var(--space-4);">
                        <x-icon :name="$icon" size="lg" />
                        <h3 class="eb-text-section-title" style="margin: var(--space-2) 0 var(--space-1);">{{ $title }}</h3>
                        <p class="eb-text-supporting" style="margin: 0 0 var(--space-3);">{{ $desc }}</p>
                        @if($routeName)
                            <x-button variant="secondary" size="sm" :href="route($routeName)">{{ $cta }}</x-button>
                        @else
                            <p class="eb-help-text eb-m-0">Available per event — open any event from the dashboard.</p>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>
    @endif
</div>
@endsection
