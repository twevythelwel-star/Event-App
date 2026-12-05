@extends('layouts.app')

@section('title', $organizer->name . ' — Events on EventBite')
@section('page-title', $organizer->name)
@section('meta-description', 'Upcoming events from ' . $organizer->name . ' on EventBite.')

@push('canonical')
    <x-canonical :url="route('organizers.show', $organizer->slug)" />
@endpush

@section('content')
@php
    $initial = mb_strtoupper(mb_substr($organizer->name, 0, 1));
    $location = trim((string) ($organizer->business_location ?? ''));
    $bio = trim((string) ($organizer->bio ?? ''));
    $socialLinks = collect((array) ($organizer->social_links ?? []))
        ->filter(fn ($url, $network) => is_string($url) && $url !== '' && in_array($network, ['website', 'instagram', 'facebook', 'x', 'tiktok', 'youtube'], true))
        ->map(fn ($url) => preg_match('#^https?://#i', $url) ? $url : 'https://'.ltrim($url, '/'))
        ->filter(fn ($url) => filter_var($url, FILTER_VALIDATE_URL) !== false && in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true))
        ->all();
@endphp

<div class="eb-checkout" style="max-width: 1040px;">
    <section class="eb-card eb-checkout-body" aria-labelledby="organizer-heading">
        <div style="display: flex; align-items: center; gap: 16px; flex-wrap: wrap;">
            <div style="width: 64px; height: 64px; border-radius: 18px; background: linear-gradient(135deg, rgba(199, 255, 69, 0.22) 0%, rgba(139, 92, 246, 0.28) 100%); border: 1px solid var(--color-accent-border); display: flex; align-items: center; justify-content: center; font-size: 26px; font-weight: 900; color: var(--color-accent);" aria-hidden="true">
                {{ $initial }}
            </div>
            <div style="flex: 1; min-width: 200px;">
                <span class="eb-text-label">Organizer</span>
                <h1 id="organizer-heading" class="eb-text-page-title" style="margin: 2px 0 0;">{{ $organizer->name }}</h1>
                <p class="eb-help-text" style="margin: 4px 0 0;">
                    @if($location !== '')<span><x-icon name="map-pin" size="sm" /> {{ $location }}</span>@endif
                    <span>{{ number_format($followersCount) }} {{ \Illuminate\Support\Str::plural('follower', $followersCount) }}</span>
                    @if($averageRating !== null)
                        <span aria-label="Average rating {{ $averageRating }} out of 5 from {{ $reviewCount }} reviews">
                            ★ {{ number_format($averageRating, 1) }} ({{ $reviewCount }} {{ \Illuminate\Support\Str::plural('review', $reviewCount) }})
                        </span>
                    @endif
                </p>
            </div>
            <div class="eb-cluster" style="gap: var(--space-2);">
                @auth
                    <form method="POST" action="{{ route('organizers.follow.toggle', $organizer->id) }}">
                        @csrf
                        <button type="submit" class="eb-btn {{ $following ? 'eb-btn-secondary' : 'eb-btn-primary' }} eb-btn-sm">
                            {{ $following ? 'Following ✓' : 'Follow' }}
                        </button>
                    </form>
                @else
                    <a href="{{ route('login') }}" class="eb-btn eb-btn-primary eb-btn-sm">Follow</a>
                @endauth
                <a href="{{ route('calendar.organizer.feed', $organizer->id) }}" class="eb-btn eb-btn-ghost eb-btn-sm" title="Subscribe in your calendar app">All events (.ics)</a>
            </div>
        </div>
        @if($bio !== '')
            <p style="margin: var(--space-3) 0 0; white-space: pre-line;">{{ $bio }}</p>
        @endif
        @if($socialLinks !== [])
            <div class="eb-cluster" style="gap: var(--space-3); margin-top: var(--space-3); flex-wrap: wrap;">
                @foreach($socialLinks as $network => $url)
                    <a href="{{ $url }}" target="_blank" rel="noopener noreferrer" class="eb-help-text" style="text-decoration: none;">
                        {{ ucfirst($network) }} ↗
                    </a>
                @endforeach
            </div>
        @endif
        @if(session('status'))
            <p class="eb-help-text" style="margin: var(--space-3) 0 0;">{{ session('status') }}</p>
        @endif
    </section>

    @if($reviews->isNotEmpty())
        <h2 class="eb-text-section-title" style="margin: var(--space-6) 0 var(--space-3);">What attendees say</h2>
        <div class="eb-stack" style="gap: var(--space-3); margin-bottom: var(--space-5);">
            @foreach($reviews as $review)
                <article class="eb-card eb-checkout-body" style="padding: var(--space-3) var(--space-4);">
                    <div class="eb-cluster" style="gap: var(--space-2); flex-wrap: wrap;">
                        <strong>{{ $review->reviewer_name }}</strong>
                        <span class="eb-badge eb-badge-success">★ {{ $review->rating }}</span>
                        <span class="eb-help-text">{{ $review->event_title }} · {{ \Illuminate\Support\Carbon::parse($review->created_at)->diffForHumans() }}</span>
                    </div>
                    @if($review->title)<p style="margin: var(--space-2) 0 0; font-weight: 600;">{{ $review->title }}</p>@endif
                    @if($review->body)<p class="eb-text-supporting" style="margin: var(--space-1) 0 0;">{{ $review->body }}</p>@endif
                </article>
            @endforeach
        </div>
    @endif

    <h2 class="eb-text-section-title" style="margin: var(--space-6) 0 var(--space-3);">
        Upcoming events <span class="eb-help-text" style="font-weight: 400;">({{ $events->count() }})</span>
    </h2>

    @if($events->isEmpty())
        <section class="eb-card eb-checkout-body">
            <p class="eb-text-supporting" style="margin: 0;">No upcoming public events right now — follow {{ $organizer->name }} to hear when they publish one.</p>
        </section>
    @else
        <div class="discovery-grid">
            @foreach($events as $event)
                <div class="event-item-card">
                    <x-event-card :event="$event" :stock="$stock[$event->id] ?? null" :saved="$savedEventIds->contains($event->id)" />
                </div>
            @endforeach
        </div>
    @endif
</div>
@endsection
