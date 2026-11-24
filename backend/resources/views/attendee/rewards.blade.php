@extends('layouts.app')

@section('title', 'Rewards & Points — EventBite')
@section('page-title', 'Rewards & Points')

@section('content')
@php
    $typeLabels = [
        'purchase' => 'Purchase',
        'attendance' => 'Event check-in',
        'referral' => 'Referral',
        'early_purchase' => 'Early bird',
        'campaign' => 'Campaign bonus',
        'redemption' => 'Reward redeemed',
        'expiration' => 'Points expired',
        'adjustment' => 'Adjustment',
    ];
@endphp
<div class="eb-dashboard-shell eb-stack" style="gap: var(--layout-section-gap);">
    <x-page-header
        title="Rewards & Points"
        badge="Loyalty wallet"
        description="Earn points on every purchase and event check-in, then redeem them for rewards.">
        <x-slot:actions>
            <x-button variant="primary" icon="ticket" :href="route('events.index')">Discover events</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- Balance summary --}}
    <section class="eb-grid-3" aria-label="Points balance">
        <div class="eb-card">
            <div class="eb-stack" style="gap: 0.25rem;">
                <span style="font-size: 0.8rem; color: var(--color-text-muted, var(--color-legacy-muted));">Available points</span>
                <strong style="font-size: 2rem;">{{ number_format($balance) }}</strong>
            </div>
        </div>
        <div class="eb-card">
            <div class="eb-stack" style="gap: 0.25rem;">
                <span style="font-size: 0.8rem; color: var(--color-text-muted, var(--color-legacy-muted));">Lifetime earned</span>
                <strong style="font-size: 2rem;">{{ number_format($lifetimePoints) }}</strong>
            </div>
        </div>
        <div class="eb-card">
            <div class="eb-stack" style="gap: 0.25rem;">
                <span style="font-size: 0.8rem; color: var(--color-text-muted, var(--color-legacy-muted));">Your referral code</span>
                <strong style="font-size: 1.4rem; font-family: monospace;">{{ $referral['code'] ?? '—' }}</strong>
            </div>
        </div>
    </section>

    {{-- Referral program --}}
    <section class="eb-card" aria-label="Referral program">
        <div class="eb-stack" style="gap: 0.75rem;">
            <h2 style="margin: 0; font-size: 1.15rem;">Refer friends, earn points</h2>
            <p style="margin: 0; color: var(--color-text-muted, var(--color-legacy-muted));">
                Share your code <code>{{ $referral['code'] ?? '' }}</code>. When a friend signs up and makes their
                first purchase, you both earn bonus points.
            </p>
            <div class="eb-grid-4">
                <div><strong>{{ number_format($referral['signups'] ?? 0) }}</strong><br><small>Signups</small></div>
                <div><strong>{{ number_format($referral['converted'] ?? 0) }}</strong><br><small>Converted</small></div>
                <div><strong>{{ number_format($referral['rewards_given'] ?? 0) }}</strong><br><small>Rewards given</small></div>
                <div><strong>{{ number_format($referral['points_earned'] ?? 0) }}</strong><br><small>Points earned</small></div>
            </div>
            @if(($referral['referred_users'] ?? collect())->isNotEmpty())
                <ul style="margin: 0; padding-left: 1.1rem;">
                    @foreach($referral['referred_users'] as $friend)
                        <li>{{ $friend->name }} — joined {{ $friend->created_at?->format('M j, Y') }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    </section>

    {{-- Reward catalog --}}
    <section aria-label="Reward catalog">
        <h2 style="font-size: 1.15rem;">Reward catalog</h2>
        @if($catalog->isEmpty())
            <x-empty-state
                icon="gift"
                title="No rewards available yet"
                description="Check back soon — hosts and the platform add new rewards regularly.">
            </x-empty-state>
        @else
            <div class="eb-grid-4">
                @foreach($catalog as $reward)
                    <div class="eb-card eb-stack" style="gap: 0.5rem;">
                        <div>
                            <strong>{{ $reward->name }}</strong>
                            <span class="eb-badge">{{ ucfirst($reward->type) }}</span>
                        </div>
                        @if($reward->description)
                            <p style="margin: 0; font-size: 0.85rem; color: var(--color-text-muted, var(--color-legacy-muted));">{{ $reward->description }}</p>
                        @endif
                        <div style="display: flex; justify-content: space-between; align-items: center;">
                            <span><strong>{{ number_format($reward->points_cost) }}</strong> pts</span>
                            <form method="POST" action="{{ route('attendee.rewards.redeem', $reward->id) }}">
                                @csrf
                                <button type="submit" class="eb-btn eb-btn-primary eb-btn-sm"
                                        @disabled($balance < $reward->points_cost)>
                                    Redeem
                                </button>
                            </form>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    {{-- Redemption history --}}
    <section aria-label="Redemption history">
        <h2 style="font-size: 1.15rem;">Redemption history</h2>
        @if($redemptions->isEmpty())
            <p style="color: var(--color-text-muted, var(--color-legacy-muted));">You haven't redeemed any rewards yet.</p>
        @else
            <div class="eb-table-wrap">
                <table class="eb-table">
                    <thead>
                        <tr><th>Reward</th><th>Points spent</th><th>Status</th><th>Redeemed</th></tr>
                    </thead>
                    <tbody>
                        @foreach($redemptions as $redemption)
                            <tr>
                                <td>{{ $redemption->reward?->name ?? 'Reward' }}</td>
                                <td>{{ number_format($redemption->points_spent) }}</td>
                                <td>{{ ucfirst($redemption->status) }}</td>
                                <td>{{ $redemption->redeemed_at?->format('M j, Y') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    {{-- Points ledger --}}
    <section aria-label="Points history">
        <h2 style="font-size: 1.15rem;">Points history</h2>
        @if($transactions->isEmpty())
            <p style="color: var(--color-text-muted, var(--color-legacy-muted));">No point activity yet — make a purchase or check in to an event to start earning.</p>
        @else
            <div class="eb-table-wrap">
                <table class="eb-table">
                    <thead>
                        <tr><th>Description</th><th>Type</th><th>Points</th><th>Date</th></tr>
                    </thead>
                    <tbody>
                        @foreach($transactions as $tx)
                            <tr>
                                <td>{{ $tx->description ?? $typeLabels[$tx->type] ?? ucfirst($tx->type) }}</td>
                                <td>{{ $typeLabels[$tx->type] ?? ucfirst($tx->type) }}</td>
                                <td style="color: {{ $tx->points >= 0 ? 'var(--color-success, var(--color-success))' : 'var(--color-danger, var(--color-error))' }}; font-weight: 600;">
                                    {{ $tx->points >= 0 ? '+' : '' }}{{ number_format($tx->points) }}
                                </td>
                                <td>{{ $tx->created_at?->format('M j, Y g:i A') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</div>
@endsection
