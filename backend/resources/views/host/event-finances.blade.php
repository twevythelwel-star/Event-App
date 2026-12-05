@extends('layouts.app')

@section('title', 'Finances — ' . $event->title . ' — EventBite')
@section('page-title', 'Event finances')

@section('content')
@php
    $fmt = fn (?string $cur, int $minor = 0) => $minor === 0 && $cur === null ? '—' : \App\Support\Money::formatMinor($minor, $cur ?: $currency);
@endphp
<div class="eb-stack" style="gap: var(--layout-section-gap);">
    <x-page-header title="Finances" :badge="$event->title"
                   description="Profitability plan, expenses and profit & loss — every figure comes from your real orders, charges and recorded expenses.">
        <x-button variant="secondary" size="sm" icon="download" :href="route('host.events.finances.export', $event->id)">Export P&L (CSV)</x-button>
        <x-button variant="secondary" size="sm" :href="route('host.settlements')">Settlements & payouts</x-button>
    </x-page-header>

    @if(session('success'))<x-alert type="success">{{ session('success') }}</x-alert>@endif
    @if($errors->any())<x-alert type="error">{{ $errors->first() }}</x-alert>@endif

    {{-- Profitability calculator (pre-publish planning) --}}
    <section class="eb-panel card" aria-labelledby="calc-heading">
        <div class="eb-card-header card-header">
            <div>
                <h2 id="calc-heading" class="eb-card-title card-title">Profitability calculator</h2>
                <p class="eb-card-subtitle card-subtitle">Estimate venue, food, staff and marketing costs against expected ticket and food revenue before you publish.</p>
            </div>
            @if($calculator)
                @if($calculator['loss_projected'])
                    <span class="eb-badge eb-badge-warning">Loss projected</span>
                @else
                    <span class="eb-badge eb-badge-success">On track</span>
                @endif
            @endif
        </div>

        <form method="POST" action="{{ route('host.events.finances.plan', $event->id) }}" class="eb-grid-3" style="gap: var(--space-4);">
            @csrf
            <x-form-field name="currency" label="Currency" :value="old('currency', $plan->currency ?? $currency)" required />
            <x-form-field name="venue_cost" label="Venue cost" type="number" step="0.01" min="0" :value="old('venue_cost', isset($plan) ? $plan->venue_cost_minor / 100 : '')" help="Deposit, hire, power, etc." />
            <x-form-field name="food_cost" label="Food & supply cost" type="number" step="0.01" min="0" :value="old('food_cost', isset($plan) ? $plan->food_cost_minor / 100 : '')" help="Ingredients, packaging, kitchen hire." />
            <x-form-field name="staff_cost" label="Staff cost" type="number" step="0.01" min="0" :value="old('staff_cost', isset($plan) ? $plan->staff_cost_minor / 100 : '')" help="Wages, uniforms, breaks." />
            <x-form-field name="marketing_cost" label="Marketing cost" type="number" step="0.01" min="0" :value="old('marketing_cost', isset($plan) ? $plan->marketing_cost_minor / 100 : '')" help="Ads, flyers, promoter spend." />
            <x-form-field name="other_cost" label="Other costs" type="number" step="0.01" min="0" :value="old('other_cost', isset($plan) ? $plan->other_cost_minor / 100 : '')" help="Insurance, permits, equipment." />
            <x-form-field name="expected_tickets" label="Expected tickets" type="number" min="0" :value="old('expected_tickets', $plan->expected_tickets ?? '')" />
            <x-form-field name="expected_ticket_revenue" label="Expected ticket revenue" type="number" step="0.01" min="0" :value="old('expected_ticket_revenue', isset($plan) ? $plan->expected_ticket_revenue_minor / 100 : '')" />
            <x-form-field name="expected_food_revenue" label="Expected food revenue" type="number" step="0.01" min="0" :value="old('expected_food_revenue', isset($plan) ? $plan->expected_food_revenue_minor / 100 : '')" />
            <div style="grid-column: 1 / -;">
                <x-form-field name="notes" label="Notes (optional)" :value="old('notes', $plan->notes ?? '')" />
            </div>
            <div class="eb-cluster" style="grid-column: 1 / -1; gap: var(--space-3);">
                <button type="submit" class="eb-btn eb-btn-primary">{{ $plan ? 'Update plan' : 'Save plan' }}</button>
                @if($plan)<span class="eb-help-text">Plan saved {{ $plan->updated_at->diffForHumans() }}.</span>@endif
            </div>
        </form>

        @if($calculator)
            <div class="eb-grid-4 eb-mt-4">
                <div class="eb-panel" style="padding: var(--space-4); text-align:center;">
                    <div class="eb-text-label">Total expected costs</div>
                    <div class="eb-text-price" style="font-size:1.4rem;">{{ $calculator['format']($calculator['total_cost']) }}</div>
                </div>
                <div class="eb-panel" style="padding: var(--space-4); text-align:center;">
                    <div class="eb-text-label">Expected revenue</div>
                    <div class="eb-text-price" style="font-size:1.4rem;">{{ $calculator['format']($calculator['expected_revenue']) }}</div>
                </div>
                <div class="eb-panel" style="padding: var(--space-4); text-align:center;">
                    <div class="eb-text-label">Expected profit</div>
                    <div class="eb-text-price" style="font-size:1.4rem; color: {{ $calculator['expected_profit'] >= 0 ? 'var(--color-success-text, #15803d)' : 'var(--color-error-text, #b91c1c)' }};">{{ $calculator['format']($calculator['expected_profit']) }}</div>
                </div>
                <div class="eb-panel" style="padding: var(--space-4); text-align:center;">
                    <div class="eb-text-label">Break-even tickets</div>
                    <div class="eb-text-price" style="font-size:1.4rem;">{{ $calculator['break_even_tickets'] ?? '—' }}</div>
                    <div class="eb-help-text eb-m-0">{{ $calculator['average_ticket_price'] ? 'at ~'.$calculator['format']($calculator['average_ticket_price']).'/ticket' : 'add expected tickets for an estimate' }}</div>
                </div>
            </div>
            @if($calculator['loss_projected'])
                <x-alert type="warning" title="Projected loss">Your estimated costs exceed expected revenue by {{ $calculator['format']($calculator['total_cost'] - $calculator['expected_revenue']) }}. Revisit pricing, costs or your sales target before publishing.</x-alert>
            @endif
        @else
            <p class="eb-help-text eb-mt-3">No plan yet — fill in the estimates above and save to see projected profit and break-even.</p>
        @endif
    </section>

    {{-- Profit & loss --}}
    <section class="eb-panel card" aria-labelledby="pnl-heading">
        <div class="eb-card-header card-header">
            <div>
                <h2 id="pnl-heading" class="eb-card-title card-title">Profit &amp; loss</h2>
                <p class="eb-card-subtitle card-subtitle">Actual revenue, refunds, platform fees, taxes and paid expenses — per currency, from settled orders only.</p>
            </div>
        </div>
        @forelse($pnl as $cur => $rows)
            <div class="eb-table-wrap" style="margin-bottom: var(--space-4);">
                <table class="eb-table">
                    <caption class="sr-only">Profit and loss for {{ $cur }}</caption>
                    <tbody>
                        <tr><th scope="row">{{ $cur }} — gross ticket &amp; food revenue (settled)</th><td class="eb-table-num">{{ \App\Support\Money::formatMinor($rows['gross_revenue'], $cur) }}</td></tr>
                        <tr><th scope="row">&nbsp;&nbsp;of which tickets</th><td class="eb-table-num eb-help-text">{{ \App\Support\Money::formatMinor($rows['ticket_revenue'], $cur) }}</td></tr>
                        <tr><th scope="row">&nbsp;&nbsp;of which food</th><td class="eb-table-num eb-help-text">{{ \App\Support\Money::formatMinor($rows['food_revenue'], $cur) }}</td></tr>
                        <tr><th scope="row">Refunds</th><td class="eb-table-num">−{{ \App\Support\Money::formatMinor($rows['refunds'], $cur) }}</td></tr>
                        <tr><th scope="row">Platform &amp; host fees</th><td class="eb-table-num">−{{ \App\Support\Money::formatMinor($rows['platform_fees'], $cur) }}</td></tr>
                        <tr><th scope="row">Sales tax collected</th><td class="eb-table-num">−{{ \App\Support\Money::formatMinor($rows['taxes'], $cur) }}</td></tr>
                        <tr><th scope="row"><strong>Net revenue</strong></th><td class="eb-table-num"><strong>{{ \App\Support\Money::formatMinor($rows['net_revenue'], $cur) }}</strong></td></tr>
                        <tr><th scope="row">Expenses paid</th><td class="eb-table-num">−{{ \App\Support\Money::formatMinor($rows['expenses_paid'], $cur) }}</td></tr>
                        <tr><th scope="row">Expenses planned (not yet paid)</th><td class="eb-table-num eb-help-text">{{ \App\Support\Money::formatMinor($rows['expenses_planned'], $cur) }}</td></tr>
                        <tr><th scope="row"><strong>Net profit / (loss)</strong></th>
                            <td class="eb-table-num"><strong style="color: {{ $rows['net_profit'] >= 0 ? 'var(--color-success-text, #15803d)' : 'var(--color-error-text, #b91c1c)' }};">{{ \App\Support\Money::formatMinor($rows['net_profit'], $cur) }}</strong></td></tr>
                        <tr><th scope="row">Pending payments (not yet settled)</th><td class="eb-table-num eb-help-text">{{ \App\Support\Money::formatMinor($rows['pending_revenue'], $cur) }}</td></tr>
                    </tbody>
                </table>
            </div>
        @empty
            <x-empty-state icon="chart" title="No financial activity yet" description="Revenue and expenses appear here once orders settle or you record expenses." />
        @endforelse
        <p class="eb-help-text">Sales tax is reported from the tax charges recorded on each order — use the export for filing support, or the <a href="{{ route('host.tax-summary') }}">sales &amp; tax summary</a> for the year across all your events. Settlements and payout timing are on the <a href="{{ route('host.settlements') }}">settlements page</a>.</p>
    </section>

    {{-- Vendor sales --}}
    @if(!empty($vendorSales))
        <section class="eb-panel card" aria-labelledby="vendors-heading">
            <div class="eb-card-header card-header">
                <div>
                    <h2 id="vendors-heading" class="eb-card-title card-title">Vendor sales</h2>
                    <p class="eb-card-subtitle card-subtitle">Per-vendor units, revenue and collection progress from settled orders — matched to approved vendor applications where names align.</p>
                </div>
            </div>
            <x-data-table caption="Sales by vendor" :columns="['Vendor', ['label' => 'Units', 'numeric' => true], ['label' => 'Revenue', 'numeric' => true], ['label' => 'Collected', 'numeric' => true], 'Contract', 'Payout']">
                @foreach($vendorSales as $v)
                    <tr>
                        <td>
                            <div class="eb-fw-7">{{ $v['name'] }}</div>
                            @unless($v['matched'])<div class="eb-help-text">No matching approved application</div>@endunless
                        </td>
                        <td class="eb-table-num">{{ $v['units'] }}</td>
                        <td class="eb-table-num">{{ \App\Support\Money::formatMinor($v['revenue_minor'], $currency) }}</td>
                        <td class="eb-table-num">{{ $v['collected'] }} <span class="eb-help-text">({{ $v['collection_rate'] }}%)</span></td>
                        <td><span class="eb-badge {{ $v['contract_status'] === 'signed' ? 'eb-badge-success' : 'eb-badge-neutral' }}">{{ $v['contract_status'] ? ucfirst(str_replace('_', ' ', $v['contract_status'])) : '—' }}</span></td>
                        <td><span class="eb-badge {{ $v['payout_status'] === 'settled' ? 'eb-badge-success' : 'eb-badge-neutral' }}">{{ $v['payout_status'] ? ucfirst(str_replace('_', ' ', $v['payout_status'])) : '—' }}</span></td>
                    </tr>
                @endforeach
            </x-data-table>
            <p class="eb-help-text eb-mt-3">Manage contracts, payouts and documents per vendor in <a href="{{ route('events.partners', ['id' => $event->id, 'tab' => 'applications']) }}">Vendors &amp; sponsors → Applications</a>.</p>
        </section>
    @endif

    {{-- Expenses --}}
    <section class="eb-panel card" aria-labelledby="expenses-heading">
        <div class="eb-card-header card-header">
            <div>
                <h2 id="expenses-heading" class="eb-card-title card-title">Expenses</h2>
                <p class="eb-card-subtitle card-subtitle">Venue hires, staff, marketing, vendors and supplies. Mark items paid when the money leaves your account.</p>
            </div>
            @foreach($expenseTotals as $cur => $t)
                <span class="eb-badge eb-badge-neutral">{{ $cur }}: {{ \App\Support\Money::formatMinor($t['paid'], $cur) }} paid · {{ \App\Support\Money::formatMinor($t['planned'], $cur) }} planned</span>
            @endforeach
        </div>

        <form method="POST" action="{{ route('host.events.finances.expenses.store', $event->id) }}" class="eb-grid-4" style="gap: var(--space-3); margin-bottom: var(--space-4);">
            @csrf
            <x-form-field name="category" label="Category" type="select" :options="\App\Models\EventExpense::CATEGORIES" required />
            <x-form-field name="payee" label="Payee / vendor (optional)" :value="old('payee')" />
            <x-form-field name="description" label="Description" :value="old('description')" required />
            <x-form-field name="amount" label="Amount" type="number" step="0.01" min="0.01" :value="old('amount')" required />
            <x-form-field name="currency" label="Currency" :value="old('currency', $currency)" required />
            <x-form-field name="expense_on" label="Date" type="date" :value="old('expense_on', now()->toDateString())" required />
            <x-form-field name="status" label="Status" type="select" :options="['planned' => 'Planned', 'paid' => 'Paid']" :value="old('status', 'planned')" required />
            <div style="display:flex; align-items:flex-end;">
                <button type="submit" class="eb-btn eb-btn-primary" style="width:100%;">Add expense</button>
            </div>
        </form>

        @if($expenses->isEmpty())
            <x-empty-state icon="receipt" title="No expenses recorded" description="Add venue hire, staff wages, marketing spend and supplier costs to see your real profit." />
        @else
            <x-data-table caption="Recorded expenses" :columns="['Date', 'Category', 'Payee', 'Description', ['label' => 'Amount', 'numeric' => true], 'Status', ['label' => '', 'numeric' => true]]">
                @foreach($expenses as $e)
                    <tr>
                        <td>{{ $e->expense_on?->format('M j, Y') }}</td>
                        <td>{{ $e->categoryLabel() }}</td>
                        <td>{{ $e->payee ?: '—' }}</td>
                        <td>{{ $e->description }}</td>
                        <td class="eb-table-num">{{ \App\Support\Money::formatMinor($e->amount_minor, $e->currency) }}</td>
                        <td><span class="eb-badge {{ $e->status === 'paid' ? 'eb-badge-success' : 'eb-badge-neutral' }}">{{ ucfirst($e->status) }}</span></td>
                        <td class="eb-table-num">
                            @if($e->status === 'planned')
                                <form method="POST" action="{{ route('host.events.finances.expenses.destroy', [$event->id, $e->id]) }}" data-confirm="Remove this planned expense?">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="eb-btn eb-btn-ghost eb-btn-sm">Remove</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-data-table>
        @endif
    </section>
</div>
@endsection
