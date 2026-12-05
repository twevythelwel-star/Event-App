@extends('layouts.app')

@section('title', 'Sales & tax summary — EventBite')
@section('page-title', 'Sales & tax summary')

@php
    $fmt = fn (int $minor, string $currency) => \App\Support\Money::formatMinor($minor, $currency);
@endphp

@section('content')
<div class="eb-dashboard-shell eb-stack" style="gap: var(--layout-section-gap);">
    <x-page-header
        title="Sales & tax summary"
        badge="Finances"
        description="Every settled sale across your events for the year, with the sales tax you collected, fees and refunds — month by month.">
        <x-slot:actions>
            <x-button variant="secondary" :href="route('host.settlements')">Settlements & payouts</x-button>
            <x-button variant="primary" :href="route('host.tax-summary.export', ['year' => $report['year']])">Download CSV</x-button>
        </x-slot:actions>
    </x-page-header>

    <form method="GET" action="{{ route('host.tax-summary') }}" class="eb-cluster" style="gap: 0.75rem; align-items: end;">
        <div>
            <label for="tax_year" class="eb-label">Year</label>
            <select id="tax_year" name="year" class="eb-select">
                @foreach($years as $option)
                    <option value="{{ $option }}" @selected($option === $report['year'])>{{ $option }}</option>
                @endforeach
            </select>
        </div>
        <x-button type="submit" variant="secondary">Show year</x-button>
    </form>

    @forelse($report['currencies'] as $currency => $data)
        <section class="eb-panel card" aria-labelledby="tax-{{ $currency }}">
            <div class="eb-card-header card-header">
                <div>
                    <h2 id="tax-{{ $currency }}" class="eb-card-title card-title">{{ $currency }} — {{ $report['year'] }}</h2>
                    <p class="eb-card-subtitle card-subtitle">
                        {{ number_format($data['total']['orders']) }} settled orders ·
                        {{ $fmt($data['total']['gross'], $currency) }} gross ·
                        <strong>{{ $fmt($data['total']['tax'], $currency) }} sales tax collected</strong>
                    </p>
                </div>
            </div>
            <div class="eb-table-wrap">
                <table class="eb-table">
                    <caption class="sr-only">Monthly sales and tax for {{ $currency }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">Month</th>
                            <th scope="col" class="eb-table-num">Orders</th>
                            <th scope="col" class="eb-table-num">Gross sales</th>
                            <th scope="col" class="eb-table-num">Tax collected</th>
                            <th scope="col" class="eb-table-num">Fees</th>
                            <th scope="col" class="eb-table-num">Refunds</th>
                            <th scope="col" class="eb-table-num">Net</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($data['months'] as $row)
                            <tr @if($row['orders'] === 0 && $row['refunds'] === 0) class="eb-help-text" @endif>
                                <th scope="row">{{ $row['month'] }}</th>
                                <td class="eb-table-num">{{ $row['orders'] }}</td>
                                <td class="eb-table-num">{{ $fmt($row['gross'], $currency) }}</td>
                                <td class="eb-table-num">{{ $fmt($row['tax'], $currency) }}</td>
                                <td class="eb-table-num">{{ $fmt($row['fees'], $currency) }}</td>
                                <td class="eb-table-num">{{ $fmt($row['refunds'], $currency) }}</td>
                                <td class="eb-table-num">{{ $fmt($row['net'], $currency) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <th scope="row">Total</th>
                            <td class="eb-table-num"><strong>{{ $data['total']['orders'] }}</strong></td>
                            <td class="eb-table-num"><strong>{{ $fmt($data['total']['gross'], $currency) }}</strong></td>
                            <td class="eb-table-num"><strong>{{ $fmt($data['total']['tax'], $currency) }}</strong></td>
                            <td class="eb-table-num"><strong>{{ $fmt($data['total']['fees'], $currency) }}</strong></td>
                            <td class="eb-table-num"><strong>{{ $fmt($data['total']['refunds'], $currency) }}</strong></td>
                            <td class="eb-table-num"><strong>{{ $fmt($data['total']['net'], $currency) }}</strong></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <h3 class="eb-card-title card-title eb-mt-3" style="font-size: 1rem;">Tax by rate</h3>
            @if($data['tax_lines'] === [])
                <p class="eb-help-text">No sales tax was charged on {{ $currency }} orders this year.</p>
            @else
                <div class="eb-table-wrap">
                    <table class="eb-table">
                        <caption class="sr-only">Sales tax by rate for {{ $currency }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">Tax shown to buyers</th>
                                <th scope="col" class="eb-table-num">Rate</th>
                                <th scope="col" class="eb-table-num">Taxable amount</th>
                                <th scope="col" class="eb-table-num">Tax collected</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($data['tax_lines'] as $line)
                                <tr>
                                    <th scope="row">{{ $line['label'] }}</th>
                                    <td class="eb-table-num">{{ $line['rate_bp'] !== null ? rtrim(rtrim(number_format($line['rate_bp'] / 100, 3), '0'), '.').'%' : 'Fixed' }}</td>
                                    <td class="eb-table-num">{{ $fmt($line['basis'], $currency) }}</td>
                                    <td class="eb-table-num">{{ $fmt($line['amount'], $currency) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @empty
        <x-empty-state icon="chart" title="No sales in {{ $report['year'] }}" description="Settled orders and refunds for the year appear here." />
    @endforelse

    <p class="eb-help-text">Sales count by order date and refunds by the date they were issued. Tax comes from the tax lines frozen on each order at checkout. This summary supports your filing; confirm what you owe with your accountant.</p>
</div>
@endsection
