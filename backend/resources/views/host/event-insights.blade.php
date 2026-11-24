@extends('layouts.app')

@section('title', 'Insights — ' . $event->title . ' — EventBite')
@section('page-title', 'Event insights')

@section('content')
<div class="eb-stack" style="gap: var(--layout-section-gap);">
    <x-page-header title="What’s happening" :badge="$event->title"
                   description="Plain-language answers computed from your real records. Confirmed figures come straight from the database; estimates are labelled and show their calculation.">
        <x-button variant="secondary" size="sm" :href="route('host.events.finances', $event->id)">Finances</x-button>
        <x-button variant="secondary" size="sm" :href="route('host.events.inventory', $event->id)">Inventory</x-button>
    </x-page-header>

    <x-alert type="info" title="How to read this">Green badges are confirmed facts from your records. Amber badges are estimates — projections that depend on assumptions stated under each answer.</x-alert>

    @foreach($insights as $domain => $group)
        <section class="eb-panel card" aria-labelledby="{{ $domain }}-heading">
            <div class="eb-card-header card-header"><div><h2 id="{{ $domain }}-heading" class="eb-card-title card-title">{{ $group['title'] }}</h2></div></div>
            <div class="eb-stack" style="gap: var(--space-4);">
                @forelse($group['insights'] as $i)
                    <article style="border-left: 3px solid {{ $i['kind'] === 'estimate' ? 'var(--color-warning, #d97706)' : 'var(--color-success, #16a34a)' }}; padding-left: var(--space-3);">
                        <div class="eb-cluster" style="gap: var(--space-2);">
                            <h3 class="eb-text-section-title" style="margin: 0; font-size: 1rem;">{{ $i['title'] }}</h3>
                            <span class="eb-badge {{ $i['kind'] === 'estimate' ? 'eb-badge-warning' : 'eb-badge-success' }}">{{ $i['kind'] === 'estimate' ? 'Estimate' : 'Confirmed' }}</span>
                        </div>
                        <p style="margin: var(--space-2) 0 0;">{{ $i['answer'] }}</p>
                        <details class="eb-mt-2">
                            <summary class="eb-help-text" style="cursor: pointer;">How we calculated this</summary>
                            <p class="eb-help-text" style="margin: var(--space-1) 0 0;">{{ $i['calculation'] }}</p>
                        </details>
                    </article>
                @empty
                    <x-empty-state icon="chart" title="Nothing to report yet" description="Insights appear once orders and activity exist for this event." />
                @endforelse
            </div>
        </section>
    @endforeach
</div>
@endsection
