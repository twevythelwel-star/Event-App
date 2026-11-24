@extends('layouts.app')

@section('title', 'Coming Soon — EventBite')
@section('page-title', 'Coming Soon')

@section('meta-description', 'Something new is coming to EventBite.')

@push('canonical')
    <x-canonical :url="route('pages.coming-soon')" />
@endpush

@push('head')
<meta name="robots" content="noindex">
@endpush

@section('content')
<div class="eb-page eb-coming-soon" style="text-align:center; padding: var(--space-8, 3rem) 1rem;">
    <x-brand-logo variant="primary" alt="EventBite" style="margin: 0 auto var(--space-4, 1rem);" />
    <h1>Something new is coming</h1>
    <p class="eb-text-supporting" style="max-width: 52ch; margin: 0 auto var(--space-5, 1.5rem);">
        We're working on something exciting for the EventBite community.
        In the meantime, there's plenty to discover.
    </p>
    <p>
        <a class="eb-btn eb-btn-primary" href="{{ route('events.index') }}">Explore events</a>
        <a class="eb-btn eb-btn-secondary" href="{{ route('home') }}">Back to homepage</a>
    </p>
</div>
@endsection
