@extends('layouts.app')

@section('title', 'Blog — EventBite')
@section('page-title', 'Blog')

@section('meta-description', 'EventBite blog — guides and news for attendees and event organizers.')

@push('canonical')
    <x-canonical :url="route('pages.blog')" />
@endpush



@section('content')
<div class="eb-page eb-blog">
    <section class="eb-about-hero">
        <x-brand-logo variant="primary" alt="EventBite" />
        <h1>The EventBite blog</h1>
        <p class="eb-text-supporting">Guides for attendees and organizers — event planning tips, feature walkthroughs and local event highlights.</p>
    </section>

    <x-empty-state
        illustration="events"
        title="Articles are on the way"
        description="We're putting together guides for finding events, buying tickets, ordering food and hosting on EventBite. Check back soon."
    />
</div>
@endsection
