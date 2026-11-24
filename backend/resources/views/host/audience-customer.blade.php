@extends('layouts.app')

@section('title', $customer->name . ' — Audience — EventBite')
@section('page-title', 'Customer profile')

@section('content')
@php
    $segmentBadge = fn (string $s) => match ($s) {
        'VIP' => 'eb-badge-success', 'Regular' => 'eb-badge-info', 'Lapsed' => 'eb-badge-warning', default => 'eb-badge-neutral',
    };
@endphp
<div class="eb-stack" style="gap: var(--layout-section-gap);">
    <x-page-header :title="$customer->name" :badge="$customer->email"
                   :description="'Segment: ' . $segment . ' · ' . $history->count() . ' orders · ' . $eventsAttended->count() . ' events attended'">
        <x-button variant="secondary" size="sm" :href="route('host.audience')">All customers</x-button>
    </x-page-header>

    <div class="eb-grid-3">
        <div class="eb-panel card" style="padding: var(--space-4); text-align:center;">
            <div class="eb-text-label">Lifetime points</div>
            <div class="eb-text-price" style="font-size:1.5rem;">{{ $points?->lifetime_points ?? 0 }}</div>
            <div class="eb-help-text eb-m-0">{{ $points?->points_balance ?? 0 }} spendable</div>
        </div>
        <div class="eb-panel card" style="padding: var(--space-4); text-align:center;">
            <div class="eb-text-label">Events attended</div>
            <div class="eb-text-price" style="font-size:1.5rem;">{{ $eventsAttended->count() }}</div>
            <div class="eb-help-text eb-m-0">Checked in at the gate</div>
        </div>
        <div class="eb-panel card" style="padding: var(--space-4); text-align:center;">
            <div class="eb-text-label">Reviews</div>
            <div class="eb-text-price" style="font-size:1.5rem;">{{ $reviews->count() }}</div>
            <div class="eb-help-text eb-m-0">{{ $reviews->avg('rating') ? round($reviews->avg('rating'), 1) . ' avg rating' : 'None yet' }}</div>
        </div>
    </div>

    @if($eventsAttended->isNotEmpty())
        <section class="eb-panel card">
            <h2 class="eb-card-title card-title">Events attended</h2>
            <ul class="eb-stack" style="gap: var(--space-1); margin: var(--space-3) 0 0; padding-left: var(--space-5);">
                @foreach($eventsAttended as $title)<li>{{ $title }}</li>@endforeach
            </ul>
        </section>
    @endif

    <section class="eb-panel card" aria-labelledby="history-heading">
        <div class="eb-card-header card-header"><div><h2 id="history-heading" class="eb-card-title card-title">Purchase history</h2>
        <p class="eb-card-subtitle card-subtitle">Every order this customer placed at your events.</p></div></div>
        <x-data-table caption="Order history" :columns="['Order', 'Event', 'When', ['label' => 'Total', 'numeric' => true], 'Status', 'Attendance']">
            @foreach($history as $h)
                <tr>
                    <td><code>{{ $h['order']->order_number }}</code></td>
                    <td>{{ $h['event_title'] }}<div class="eb-help-text">{{ $h['event_when'] }}</div></td>
                    <td class="eb-help-text">{{ $h['order']->created_at->diffForHumans() }}</td>
                    <td class="eb-table-num">{{ \App\Support\Money::formatMinor((int) $h['order']->total_minor, $h['order']->currency ?: 'USD') }}</td>
                    <td><x-status-indicator :status="$h['order']->status" /></td>
                    <td>{{ $h['order']->checked_in_at ? 'Checked in' : '—' }}</td>
                </tr>
            @endforeach
        </x-data-table>
    </section>

    @if($reviews->isNotEmpty())
        <section class="eb-panel card" aria-labelledby="reviews-heading">
            <div class="eb-card-header card-header"><div><h2 id="reviews-heading" class="eb-card-title card-title">Feedback</h2>
            <p class="eb-card-subtitle card-subtitle">Reviews this customer left on your events.</p></div></div>
            @foreach($reviews as $r)
                <div style="padding: var(--space-3) 0; border-bottom: 1px solid var(--color-border);">
                    <div class="eb-cluster" style="gap: var(--space-2);">
                        <strong>{{ str_repeat('★', $r->rating) }}{{ str_repeat('☆', 5 - $r->rating) }}</strong>
                        <span class="eb-help-text">{{ $r->created_at->diffForHumans() }}{{ $r->is_visible ? '' : ' · hidden by moderation' }}</span>
                    </div>
                    @if($r->body)<p style="margin: var(--space-2) 0 0;">{{ $r->body }}</p>@endif
                </div>
            @endforeach
        </section>
    @endif
</div>
@endsection
