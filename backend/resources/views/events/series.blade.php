@extends('layouts.app')

@section('title', 'Event Series — EventBite')
@section('page-title', 'Recurring Events')

@push('breadcrumbs')
    <x-breadcrumbs :items="[
        ['name' => 'Home', 'url' => route('home')],
        ['name' => 'Event Series', 'url' => route('event-series.index')],
    ]" />
@endpush

@section('content')
    {{-- Series management styles live in public/css/07-page-specific.css and 11-mobile-enhancements.css. --}}

<x-page-header
    title="Recurring Events"
    description="Run the same event on a schedule — weekly, every two weeks, or monthly. Each occurrence becomes its own draft you can review, price and publish independently.">
    <x-slot:actions>
        <a href="{{ route('events.create') }}" class="eb-btn eb-btn-secondary">New single event</a>
    </x-slot:actions>
</x-page-header>

<div class="eb-stack" style="gap: var(--space-6); margin-top: var(--space-4);">

    {{-- Create a series --}}
    <section class="card-navy" aria-labelledby="new-series-heading">
        <h2 id="new-series-heading" class="eb-text-section-title" style="margin: 0 0 var(--space-3);">New series</h2>
        <form method="POST" action="{{ route('event-series.store') }}" class="eb-stack" style="gap: var(--space-3);">
            @csrf

            <div class="form-field">
                <label for="template_event_id" class="form-label">Repeats this event</label>
                <select id="template_event_id" name="template_event_id" class="form-control" required>
                    <option value="">Choose an event…</option>
                    @foreach($templates as $template)
                        <option value="{{ $template->id }}" @selected((string) old('template_event_id') === (string) $template->id)>
                            {{ $template->title }} — {{ $template->event_date_iso ? \Illuminate\Support\Carbon::parse($template->event_date_iso)->format('M j, Y') : 'date TBA' }}
                        </option>
                    @endforeach
                </select>
                @error('template_event_id')<p class="form-error">{{ $message }}</p>@enderror
                <p class="eb-help-text">Details, ticket tiers and menu items are copied to every occurrence.</p>
            </div>

            <div class="form-field">
                <label for="title" class="form-label">Series name <span class="eb-text-muted">(optional)</span></label>
                <input id="title" name="title" type="text" class="form-control" maxlength="255"
                       value="{{ old('title') }}" placeholder="Defaults to the event title">
                @error('title')<p class="form-error">{{ $message }}</p>@enderror
            </div>

            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: var(--space-3);">
                <div class="form-field">
                    <label for="frequency" class="form-label">Frequency</label>
                    <select id="frequency" name="frequency" class="form-control" required>
                        @foreach($frequencies as $key => $label)
                            <option value="{{ $key }}" @selected(old('frequency', 'weekly') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('frequency')<p class="form-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field">
                    <label for="first_occurrence_date" class="form-label">First occurrence</label>
                    <input id="first_occurrence_date" name="first_occurrence_date" type="date" class="form-control" required
                           value="{{ old('first_occurrence_date') }}">
                    @error('first_occurrence_date')<p class="form-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field">
                    <label for="end_date" class="form-label">Ends on <span class="eb-text-muted">(optional)</span></label>
                    <input id="end_date" name="end_date" type="date" class="form-control"
                           value="{{ old('end_date') }}" min="{{ old('first_occurrence_date') }}">
                    @error('end_date')<p class="form-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field">
                    <label for="occurrences_count" class="form-label">Occurrences</label>
                    <input id="occurrences_count" name="occurrences_count" type="number" class="form-control"
                           min="1" max="{{ \App\Models\EventSeries::MAX_OCCURRENCES }}" value="{{ old('occurrences_count', 8) }}">
                    @error('occurrences_count')<p class="form-error">{{ $message }}</p>@enderror
                    <p class="eb-help-text">Whichever comes first — the end date or this count — stops the series.</p>
                </div>
            </div>

            <div>
                <button type="submit" class="eb-btn eb-btn-primary">Create series</button>
            </div>
        </form>
    </section>

    {{-- Existing series --}}
    <section aria-labelledby="series-list-heading">
        <h2 id="series-list-heading" class="eb-text-section-title" style="margin: 0 0 var(--space-3);">Your series</h2>

        @if($series->isEmpty())
            <div class="card-navy">
                <p class="eb-text-supporting eb-m-0">No recurring events yet. Create one above to run an event on a schedule.</p>
            </div>
        @else
            <ul class="eb-stack" style="gap: var(--space-3); list-style: none; margin: 0; padding: 0;">
                @foreach($series as $item)
                    <li class="card-navy eb-between">
                        <div style="min-width: 0;">
                            <div class="eb-cluster" style="gap: var(--space-2);">
                                <a href="{{ route('event-series.show', $item) }}" style="font-weight: 800; color: var(--color-legacy-heading); text-decoration: none;">
                                    {{ $item->title }}
                                </a>
                                <span class="eb-badge {{ $item->status === 'active' ? 'eb-badge-success' : ($item->status === 'paused' ? 'eb-badge-warning' : 'eb-badge-error') }}">{{ ucfirst($item->status) }}</span>
                            </div>
                            <p class="eb-help-text" style="margin: 4px 0 0;">
                                {{ $item->frequencyLabel() }} · from {{ $item->first_occurrence_date->format('M j, Y') }}
                                · {{ $item->occurrences_count }} occurrence(s){{ $item->end_date ? ' · ends ' . $item->end_date->format('M j, Y') : '' }}
                                · {{ $item->events()->withoutGlobalScopes()->count() }} event(s) created
                            </p>
                        </div>
                        <a href="{{ route('event-series.show', $item) }}" class="eb-btn eb-btn-secondary">Manage</a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
@endsection
