@extends('layouts.app')

@section('title', $title . ' — EventBite')
@section('page-title', $title)

@section('content')
<div class="eb-dashboard-shell iu-max-width-640px iu-margin-0-auto">
    <section class="eb-card eb-panel iu-text-align-center iu-padding-2-5rem-1-5rem" aria-labelledby="qr-status-title">
        <span class="eb-badge eb-badge-warning iu-margin-bottom-1rem">{{ $badge }}</span>
        <h1 id="qr-status-title" class="eb-text-section-title iu-margin-0-0-0-5rem">{{ $title }}</h1>
        @if($eventTitle)
            <p class="eb-text-card-title iu-margin-0-0-0-75rem">{{ $eventTitle }}</p>
        @endif
        <p class="eb-text-supporting iu-margin-0-0-1-5rem">{{ $message }}</p>
        <div class="eb-cluster iu-justify-content-center iu-gap-var-space-2">
            <x-button variant="primary" icon="events" :href="route('events.index')">Browse events</x-button>
            <x-button variant="secondary" :href="route('home')">EventBite home</x-button>
        </div>
        <p class="eb-help-text iu-margin-top-1-25rem">
            Scanned a promotional event code? It opens event details only — tickets are admitted with your personal ticket QR.
        </p>
    </section>
</div>
@endsection
