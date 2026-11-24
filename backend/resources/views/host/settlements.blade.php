@extends('layouts.app')

@section('title', 'Settlements & Payouts — EventBite')
@section('page-title', 'Settlements & Payouts')

@php
    $fmt = fn (?int $minor, string $currency = 'USD') => \App\Support\Money::formatMinor((int) $minor, $currency);
    $statusBadge = fn (string $status) => match ($status) {
        'completed' => 'eb-badge-success',
        'processing' => 'eb-badge-info',
        'scheduled' => 'eb-badge-info',
        'pending' => 'eb-badge-warning',
        'failed' => 'eb-badge-error',
        'cancelled' => 'eb-badge-neutral',
        default => 'eb-badge-neutral',
    };
@endphp

@section('content')
<div class="eb-dashboard-shell eb-stack" style="gap: var(--layout-section-gap);">
    <x-page-header
        title="Settlements & payouts"
        badge="Payments"
        description="Every payment we process for you, the fees taken, what you're owed and when the next payout runs.">
        <x-slot:actions>
            <x-button variant="secondary" :href="route('host.dashboard')">Host dashboard</x-button>
        </x-slot:actions>
    </x-page-header>

    @if(session('success'))
        <div class="eb-alert eb-alert-success">{{ session('success') }}</div>
    @endif

    {{-- Payout schedule --}}
    <section class="eb-card" aria-label="Payout schedule" style="padding: 1rem 1.25rem;">
        <div class="eb-cluster" style="justify-content: space-between; flex-wrap: wrap; gap: 0.75rem;">
            <div>
                <strong>Payout schedule:</strong>
                every <strong>{{ ucfirst($payout_schedule['frequency']) }}</strong>
                · next run <strong>{{ $payout_schedule['next_run'] }}</strong>
                · method <strong>{{ ucwords(str_replace('_', ' ', $payout_schedule['method'])) }}</strong>
            </div>
            <div class="eb-help-text">
                Funds become eligible {{ $payout_schedule['payout_delay_days'] }} day(s) after payment.
                Fees are itemised on every settlement below.
            </div>
        </div>
    </section>

    {{-- Per-currency summary --}}
    <section class="eb-grid-3" aria-label="Settlement summary">
        @forelse($summary as $row)
            <div class="eb-card" style="padding: 1rem 1.25rem;">
                <div class="eb-help-text">{{ $row['currency'] }} totals</div>
                <div style="display:grid; gap:0.35rem; margin-top:0.5rem;">
                    <div><span class="eb-badge eb-badge-warning">Pending</span> {{ $fmt($row['pending_minor'], $row['currency']) }}</div>
                    <div><span class="eb-badge eb-badge-info">Processing</span> {{ $fmt($row['processing_minor'], $row['currency']) }}</div>
                    <div><span class="eb-badge eb-badge-success">Paid out</span> {{ $fmt($row['completed_minor'], $row['currency']) }}</div>
                    <div class="eb-help-text">Fees on unsettled funds: {{ $fmt($row['fees_minor'], $row['currency']) }}
                        @if($row['next_payout_at']) · next payout {{ $row['next_payout_at'] }} @endif
                    </div>
                </div>
            </div>
        @empty
            <div class="eb-card" style="padding: 1rem 1.25rem;">
                <p class="eb-text-supporting eb-m-0">No settlements yet. When a card or processor payment succeeds, it will appear here with its fee breakdown.</p>
            </div>
        @endforelse
    </section>

    {{-- Settlements --}}
    <section id="settlements" class="eb-stack">
        <div class="eb-section-header">
            <div>
                <h2 class="eb-text-section-title eb-m-0">Settlements</h2>
                <p class="eb-text-supporting eb-m-0">Each processor payment, its fees and when the money reaches you.</p>
            </div>
        </div>
        <x-data-table caption="Settlements" :columns="['Order', 'Event', ['label' => 'Gross', 'numeric' => true], ['label' => 'Fees', 'numeric' => true], ['label' => 'Net', 'numeric' => true], 'Status', 'Expected payout', 'Fee breakdown']"
                      :empty="$settlements->isEmpty()" empty-title="No settlements yet" empty-text="Settlements appear here after processor payments succeed.">
            @foreach($settlements as $settlement)
                <tr>
                    <td style="font-family: var(--font-mono);">{{ $settlement->order?->order_number ?? '—' }}</td>
                    <td>{{ $settlement->event?->title ?? '—' }}</td>
                    <td class="eb-table-num">{{ $fmt($settlement->gross_amount_minor, $settlement->currency) }}</td>
                    <td class="eb-table-num">{{ $fmt($settlement->fees_minor, $settlement->currency) }}</td>
                    <td class="eb-table-num"><strong>{{ $fmt($settlement->net_amount_minor, $settlement->currency) }}</strong></td>
                    <td><span class="eb-badge {{ $statusBadge($settlement->status) }}">{{ ucfirst($settlement->status) }}</span></td>
                    <td class="eb-help-text">
                        @if($settlement->status === 'completed' && $settlement->completed_at)
                            Paid out {{ $settlement->completed_at->format('M j, Y') }}
                        @elseif($settlement->expected_payout_at)
                            {{ $settlement->expected_payout_at->format('M j, Y') }}
                        @else
                            —
                        @endif
                    </td>
                    <td>
                        @if($settlement->feeBreakdowns->isNotEmpty())
                            <details>
                                <summary class="eb-help-text" style="cursor:pointer;">{{ $settlement->feeBreakdowns->count() }} fee{{ $settlement->feeBreakdowns->count() === 1 ? '' : 's' }}</summary>
                                <ul style="margin:0.35rem 0 0; padding-left:1.1rem;">
                                    @foreach($settlement->feeBreakdowns as $fee)
                                        <li>{{ $fee->label }}: {{ $fmt($fee->amount_minor, $fee->currency) }}@if($fee->rate_bp) ({{ rtrim(rtrim(number_format($fee->rate_bp / 100, 2), '0'), '.') }}%)@endif</li>
                                    @endforeach
                                </ul>
                            </details>
                        @else
                            <span class="eb-help-text">—</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-data-table>
    </section>

    {{-- Payout history --}}
    <section id="payouts" class="eb-stack">
        <div class="eb-section-header">
            <div>
                <h2 class="eb-text-section-title eb-m-0">Payout history</h2>
                <p class="eb-text-supporting eb-m-0">Scheduled and completed disbursements to your account.</p>
            </div>
        </div>
        <x-data-table caption="Payouts" :columns="[['label' => 'Scheduled', 'numeric' => false], 'Status', 'Method', ['label' => 'Gross', 'numeric' => true], ['label' => 'Fees', 'numeric' => true], ['label' => 'Net', 'numeric' => true], 'Settlements', 'Details']"
                      :empty="$payouts->isEmpty()" empty-title="No payouts yet" empty-text="Your first payout is scheduled once eligible settlements are batched.">
            @foreach($payouts as $payout)
                <tr>
                    <td>{{ $payout->scheduled_for?->format('M j, Y') }}</td>
                    <td>
                        <span class="eb-badge {{ $statusBadge($payout->status) }}">{{ ucfirst($payout->status) }}</span>
                        @if($payout->failure_reason)<div class="eb-help-text">{{ $payout->failure_reason }}</div>@endif
                    </td>
                    <td>{{ ucwords(str_replace('_', ' ', $payout->method)) }}</td>
                    <td class="eb-table-num">{{ $fmt($payout->gross_minor, $payout->currency) }}</td>
                    <td class="eb-table-num">{{ $fmt($payout->fees_minor, $payout->currency) }}</td>
                    <td class="eb-table-num"><strong>{{ $fmt($payout->net_minor, $payout->currency) }}</strong></td>
                    <td class="eb-table-num">{{ $payout->settlements_count }}</td>
                    <td class="eb-help-text">
                        @if($payout->completed_at) Completed {{ $payout->completed_at->format('M j, Y') }}@endif
                        @if($payout->provider_reference) · {{ $payout->provider_reference }}@endif
                    </td>
                </tr>
            @endforeach
        </x-data-table>
    </section>
</div>
@endsection
