@extends('layouts.app')

@section('title', 'Translations — ' . $event->title)
@section('page-title', 'Event translations')

@section('content')
@php
    $declared = $declared ?? [];
@endphp
<div class="eb-stack" style="gap: var(--space-5);">
    <x-page-header title="Translations" :badge="$event->title"
                   description="Translate the event's public content for the languages declared on this event. Leave a field empty to keep the original.">
        <x-button variant="secondary" size="sm" :href="route('events.edit', $event->id)">Edit event</x-button>
    </x-page-header>

    @if(session('status'))<x-alert type="success">{{ session('status') }}</x-alert>@endif
    @if($errors->any())<x-alert type="error" title="Not saved"><ul style="margin:4px 0 0;padding-left:1.1rem;">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></x-alert>@endif

    @if(empty($declared))
        <x-empty-state icon="globe" title="No languages declared"
            description="Add the languages this event serves (locale codes like es, ht, fr) in the event's details, then translate its content here." />
        <div><x-button variant="secondary" size="sm" :href="route('events.edit', $event->id)">Edit event</x-button></div>
    @else
        <p class="eb-help-text eb-m-0">
            Declared languages: <strong>{{ implode(', ', $declared) }}</strong>.
            Visit the public event page with <code>?lang={{ $declared[0] }}</code> to preview.
        </p>

        <form method="POST" action="{{ route('host.events.translations.save', $event->id) }}" class="eb-stack" style="gap: var(--space-5);">
            @csrf
            @foreach($declared as $i => $locale)
                @php $t = $translations->get($locale); @endphp
                <section class="eb-panel card" aria-labelledby="lang-{{ $i }}">
                    <div class="eb-card-header card-header"><div>
                        <h2 id="lang-{{ $i }}" class="eb-card-title card-title">{{ strtoupper($locale) }}</h2>
                        <p class="eb-card-subtitle card-subtitle">
                            @if($t) Translation saved · last updated {{ $t->updated_at->diffForHumans() }}
                            @else No translation yet — the event page falls back to the original text. @endif
                        </p>
                    </div></div>
                    <input type="hidden" name="translations[{{ $i }}][locale]" value="{{ $locale }}">
                    <div class="eb-stack" style="gap: var(--space-3);">
                        <x-form-field :name="\"translations[$i][title]\"" :id="\"tr-$i-title\"" label="Title" :value="old(\"translations.$i.title\", $t?->title)" maxlength="160" />
                        <x-form-field :name="\"translations[$i][summary]\"" :id="\"tr-$i-summary\"" label="Summary" type="textarea" :value="old(\"translations.$i.summary\", $t?->summary)" />
                        <x-form-field :name="\"translations[$i][description]\"" :id="\"tr-$i-description\"" label="Description" type="textarea" :value="old(\"translations.$i.description\", $t?->description)" />
                        <x-form-field :name="\"translations[$i][venue_instructions]\"" :id="\"tr-$i-venue\"" label="Arrival & entry instructions" :value="old(\"translations.$i.venue_instructions\", $t?->venue_instructions)" maxlength="500" />
                    </div>
                </section>
            @endforeach
            <div><button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true">Save translations</button></div>
        </form>
    @endif
</div>
@endsection
