@extends('layouts.app')

@section('title', 'Reward Campaigns — EventBite')
@section('page-title', 'Reward Campaigns')

@section('content')
<div class="eb-dashboard-shell eb-stack" style="gap: var(--layout-section-gap);">
    <x-page-header
        title="Reward campaigns"
        badge="Host tools"
        description="Create point campaigns that reward attendees for engagement, and manage the rewards they can redeem.">
        <x-slot:actions>
            <x-button variant="primary" :href="route('host.dashboard')">Host dashboard</x-button>
        </x-slot:actions>
    </x-page-header>

    @if(session('success'))
        <div class="eb-alert eb-alert-success">{{ session('success') }}</div>
    @endif
    @if($errors->any())
        <div class="eb-alert eb-alert-danger">{{ $errors->first() }}</div>
    @endif

    {{-- Create campaign --}}
    <section class="eb-card" aria-label="Create campaign">
        <div class="eb-stack" style="gap: 0.75rem;">
            <h2 style="margin: 0; font-size: 1.15rem;">New campaign</h2>
            <form method="POST" action="{{ route('api.host.reward-campaigns.store') }}" class="eb-stack" style="gap: 0.75rem;">
                @csrf
                <div class="eb-grid-2">
                    <label class="eb-field">
                        <span>Campaign name</span>
                        <input type="text" name="name" required maxlength="120" placeholder="e.g. Summer Fest Bonus">
                    </label>
                    <label class="eb-field">
                        <span>Points per action</span>
                        <input type="number" name="points_reward" required min="1" value="100">
                    </label>
                </div>
                <label class="eb-field">
                    <span>Description</span>
                    <textarea name="description" rows="2" maxlength="2000" placeholder="What does this campaign reward?"></textarea>
                </label>
                <div class="eb-grid-2">
                    <label class="eb-field">
                        <span>Start date</span>
                        <input type="date" name="start_date">
                    </label>
                    <label class="eb-field">
                        <span>End date</span>
                        <input type="date" name="end_date">
                    </label>
                </div>
                <div>
                    <button type="submit" class="eb-btn eb-btn-primary">Create campaign</button>
                </div>
            </form>
        </div>
    </section>

    {{-- Campaigns --}}
    <section aria-label="Your campaigns">
        <h2 style="font-size: 1.15rem;">Your campaigns</h2>
        @if($campaigns->isEmpty())
            <x-empty-state
                icon="star"
                title="No campaigns yet"
                description="Create a campaign above to start rewarding attendees with bonus points.">
            </x-empty-state>
        @else
            <div class="eb-stack" style="gap: 0.75rem;">
                @foreach($campaigns as $campaign)
                    @php $stats = $analytics->firstWhere('campaign.id', $campaign->id); @endphp
                    <div class="eb-card">
                        <div class="eb-stack" style="gap: 0.5rem;">
                            <div class="eb-between">
                                <div>
                                    <strong>{{ $campaign->name }}</strong>
                                    <span class="eb-badge">{{ $campaign->is_active ? ($campaign->isLive() ? 'Live' : 'Scheduled/Ended') : 'Paused' }}</span>
                                </div>
                                <span>{{ number_format($campaign->points_reward) }} pts per action</span>
                            </div>
                            @if($campaign->description)
                                <p style="margin: 0; font-size: 0.85rem; color: var(--color-text-muted, #94A3B8);">{{ $campaign->description }}</p>
                            @endif
                            <div class="eb-grid-4">
                                <div><strong>{{ number_format($stats['participants'] ?? 0) }}</strong><br><small>Participants</small></div>
                                <div><strong>{{ number_format($stats['points_awarded'] ?? 0) }}</strong><br><small>Points awarded</small></div>
                                <div><strong>{{ number_format($stats['points_redeemed'] ?? 0) }}</strong><br><small>Points redeemed</small></div>
                                <div><strong>{{ number_format($stats['redemptions_completed'] ?? 0) }}</strong><br><small>Redemptions</small></div>
                            </div>
                            <form class="eb-cluster-sm" method="POST" action="{{ route('api.host.reward-campaigns.update', $campaign->id) }}">
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="is_active" value="{{ $campaign->is_active ? '0' : '1' }}">
                                <button type="submit" class="eb-btn eb-btn-ghost eb-btn-sm">
                                    {{ $campaign->is_active ? 'Pause' : 'Activate' }}
                                </button>
                                <a class="eb-btn eb-btn-ghost eb-btn-sm" href="{{ route('api.host.reward-campaigns.analytics', $campaign->id) }}">Analytics (JSON)</a>
                            </form>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    {{-- Host rewards --}}
    <section aria-label="Your rewards">
        <h2 style="font-size: 1.15rem;">Your rewards</h2>
        @if($rewards->isEmpty())
            <p style="color: var(--color-text-muted, #94A3B8);">No host-specific rewards yet. Create one via the API at <code>POST /api/v1/host/rewards</code>.</p>
        @else
            <div class="eb-table-wrap">
                <table class="eb-table">
                    <thead>
                        <tr><th>Name</th><th>Type</th><th>Points cost</th><th>Inventory</th><th>Status</th></tr>
                    </thead>
                    <tbody>
                        @foreach($rewards as $reward)
                            <tr>
                                <td>{{ $reward->name }}</td>
                                <td>{{ ucfirst($reward->type) }}</td>
                                <td>{{ number_format($reward->points_cost) }}</td>
                                <td>{{ $reward->inventory === null ? 'Unlimited' : number_format($reward->inventory) }}</td>
                                <td>{{ $reward->is_active ? 'Active' : 'Inactive' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</div>
@endsection
