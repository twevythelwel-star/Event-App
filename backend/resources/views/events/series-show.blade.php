@extends('layouts.app')

@section('title', $series->title . ' — Event Series')
@section('page-title', $series->title)

@push('breadcrumbs')
    <x-breadcrumbs :items="[
        ['name' => 'Home', 'url' => route('home')],
        ['name' => 'Event Series', 'url' => route('event-series.index')],
        ['name' => $series->title, 'url' => null],
    ]" />
@endpush

@section('content')
    <x-page-header
        title="{{ $series->title }}"
        :description="$series->frequencyLabel() . ' · first occurrence ' . $series->first_occurrence_date->format('M j, Y') . ($series->end_date ? ' · ends ' . $series->end_date->format('M j, Y') : '') . ' · ' . $series->timezone"
        badge="{{ ucfirst($series->status) }}">
        <x-slot:actions>
            @if($series->isActive())
                <form method="POST" action="{{ route('event-series.generate', $series) }}">
                    @csrf
                    <button type="submit" class="eb-btn eb-btn-primary">{{ $pendingDates === [] ? 'All occurrences generated' : 'Generate ' . count($pendingDates) . ' draft(s)' }}</button>
                </form>
            @endif
            <a href="{{ route('events.create') }}" class="eb-btn eb-btn-secondary">New single event</a>
        </x-slot:actions>
    </x-page-header>

    <div class="eb-stack" style="gap: var(--space-6); margin-top: var(--space-4);">

        {{-- Schedule summary --}}
        <section class="card-navy" aria-labelledby="schedule-heading">
            <h2 id="schedule-heading" class="eb-text-section-title" style="margin: 0 0 var(--space-3);">Schedule</h2>
            <dl style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: var(--space-3); margin: 0;">
                <div><dt class="eb-text-label" style="color: var(--color-text-muted);">Repeats</dt><dd style="margin: 2px 0 0; font-weight: 700;">{{ $series->frequencyLabel() }}</dd></div>
                <div><dt class="eb-text-label" style="color: var(--color-text-muted);">First occurrence</dt><dd style="margin: 2px 0 0; font-weight: 700;">{{ $series->first_occurrence_date->format('l, M j, Y') }}</dd></div>
                <div><dt class="eb-text-label" style="color: var(--color-text-muted);">Occurrences</dt><dd style="margin: 2px 0 0; font-weight: 700;">{{ count($occurrenceDates) }} planned</dd></div>
                <div><dt class="eb-text-label" style="color: var(--color-text-muted);">Generated</dt><dd style="margin: 2px 0 0; font-weight: 700;">{{ $series->events->count() }} event(s)</dd></div>
                <div><dt class="eb-text-label" style="color: var(--color-text-muted);">Timezone</dt><dd style="margin: 2px 0 0; font-weight: 700;">{{ $series->timezone }}</dd></div>
            </dl>
            @if($series->templateEvent)
                <p class="eb-help-text" style="margin: var(--space-3) 0 0;">
                    Cloned from <a href="{{ route('events.edit', $series->templateEvent->id) }}" style="color: var(--color-accent);">{{ $series->templateEvent->title }}</a>
                    — details, ticket tiers and menu items carry over to each occurrence.
                </p>
            @endif
        </section>

        {{-- Pending occurrences --}}
        @if($series->isActive() && $pendingDates !== [])
            <section class="card-navy" aria-labelledby="pending-heading">
                <h2 id="pending-heading" class="eb-text-section-title" style="margin: 0 0 var(--space-2);">Not generated yet</h2>
                <p class="eb-help-text" style="margin: 0 0 var(--space-2);">{{ count($pendingDates) }} occurrence(s) still need an event.</p>
                <div class="eb-cluster" style="gap: var(--space-2); flex-wrap: wrap;">
                    @foreach($pendingDates as $date)
                        <span class="eb-badge eb-badge-neutral">{{ \Illuminate\Support\Carbon::parse($date, $series->timezone)->format('D, M j, Y') }}</span>
                    @endforeach
                </div>
            </section>
        @endif

        {{-- Generated events --}}
        <section aria-labelledby="occurrences-heading">
            <h2 id="occurrences-heading" class="eb-text-section-title" style="margin: 0 0 var(--space-3);">Occurrences</h2>
            @if($series->events->isEmpty())
                <div class="card-navy">
                    <p class="eb-text-supporting eb-m-0">No events generated yet. Use “Generate drafts” to create one draft per occurrence.</p>
                </div>
            @else
                <ul class="eb-stack" style="gap: var(--space-2); list-style: none; margin: 0; padding: 0;">
                    @foreach($series->events as $occurrence)
                        <li class="card-navy eb-between">
                            <div style="min-width: 0;">
                                <div class="eb-cluster" style="gap: var(--space-2);">
                                    <a href="{{ route('events.edit', $occurrence->id) }}" style="font-weight: 700; color: var(--color-legacy-heading); text-decoration: none;">{{ $occurrence->title }}</a>
                                    <span class="eb-badge {{ match($occurrence->status) { 'published' => 'eb-badge-success', 'cancelled' => 'eb-badge-error', default => 'eb-badge-neutral' } }}">{{ ucfirst($occurrence->status) }}</span>
                                </div>
                                <p class="eb-help-text" style="margin: 2px 0 0;">
                                    {{ $occurrence->event_date_iso ? \Illuminate\Support\Carbon::parse($occurrence->event_date_iso, $series->timezone)->format('l, M j, Y') : 'Date TBA' }}
                                    · {{ $occurrence->venue_name ?: 'Venue TBA' }}
                                </p>
                            </div>
                            <div class="eb-cluster" style="gap: var(--space-2);">
                                @if($occurrence->status === 'published')
                                    <a href="{{ route('events.show', $occurrence->id) }}" class="eb-btn eb-badge eb-badge-info" style="text-decoration: none;">View public page</a>
                                @endif
                                <a href="{{ route('events.edit', $occurrence->id) }}" class="eb-btn eb-btn-secondary">Edit</a>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        {{-- Series controls --}}
        <section class="card-navy" aria-labelledby="controls-heading">
            <h2 id="controls-heading" class="eb-text-section-title" style="margin: 0 0 var(--space-2);">Series controls</h2>
            <p class="eb-help-text" style="margin: 0 0 var(--space-3);">
                Pausing stops new drafts from being generated. Cancelling also cancels every occurrence that was never published — published events stay live until you unpublish them yourself.
            </p>
            <div class="eb-cluster" style="gap: var(--space-2); flex-wrap: wrap;">
                @if($series->status !== 'active')
                    <form method="POST" action="{{ route('event-series.update-status', $series) }}">
                        @csrf
                        <input type="hidden" name="status" value="active">
                        <button type="submit" class="eb-btn eb-btn-primary">Resume series</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('event-series.update-status', $series) }}">
                        @csrf
                        <input type="hidden" name="status" value="paused">
                        <button type="submit" class="eb-btn eb-btn-secondary">Pause series</button>
                    </form>
                @endif
                @if($series->status !== 'cancelled')
                    <form method="POST" action="{{ route('event-series.update-status', $series) }}"
                          data-confirm="Cancel this series? Unpublished occurrences will be cancelled too.">
                        @csrf
                        <input type="hidden" name="status" value="cancelled">
                        <button type="submit" class="eb-btn" style="background: var(--color-error, #dc2626); color: #fff;">Cancel series</button>
                    </form>
                @endif
            </div>
        </section>
    </div>
@endsection
