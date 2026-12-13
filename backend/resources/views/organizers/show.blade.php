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
    $networkLabels = ['website' => 'Website', 'instagram' => 'Instagram', 'facebook' => 'Facebook', 'x' => 'X', 'tiktok' => 'TikTok', 'youtube' => 'YouTube'];
    $brandAccent = $branding['accent'];
    $feedUrl = route('calendar.organizer.feed', $organizer->id);
    $webcalUrl = preg_replace('#^https?://#i', 'webcal://', $feedUrl);
@endphp

<div class="eb-checkout iu-max-width-1040px">
    <section class="eb-card eb-checkout-body" aria-labelledby="organizer-heading"
             @if($brandAccent) data-brand-accent="{{ $brandAccent }}" style="border-top: 4px solid {{ $brandAccent }};" @endif>
        <div class="iu-display-flex iu-align-items-center iu-gap-16px iu-flex-wrap-wrap">
            @if($branding['logo_url'])
                <img class="iu-width-64px iu-height-64px iu-border-radius-18px iu-object-fit-cover iu-border-1px-solid-var-color-accent-border" src="{{ $branding['logo_url'] }}" alt="{{ $organizer->name }} logo" width="64" height="64"
                    >
            @else
                <div class="iu-width-64px iu-height-64px iu-border-radius-18px iu-background-linear-gradient-135deg-rgba-199-255-69-0-22-0-rgba-139-92-246-0-28-100 iu-border-1px-solid-var-color-accent-border iu-display-flex iu-align-items-center iu-justify-content-center iu-font-size-26px iu-font-weight-900" style="color: {{ $brandAccent ?? 'var(--color-accent)' }}" aria-hidden="true">
                    {{ $initial }}
                </div>
            @endif
            <div class="iu-flex-1 iu-min-width-200px">
                <span class="eb-text-label">{{ ($restaurant ?? null) ? ($organizer->businessType()?->label() ?? 'Restaurant') : 'Organizer' }}</span>
                <h1 id="organizer-heading" class="eb-text-page-title iu-margin-2px-0-0">
                    {{ $organizer->name }}
                    @if($isVerified)
                        <span class="eb-badge eb-badge-success iu-vertical-align-middle iu-font-size-12px" title="EventBite reviewed this organizer's government ID">✓ Verified organizer</span>
                    @endif
                </h1>
                @if($branding['tagline'])
                    <p class="eb-text-supporting iu-margin-4px-0-0">{{ $branding['tagline'] }}</p>
                @endif
                <p class="eb-help-text iu-margin-4px-0-0">
                    @if($location !== '')<span><x-icon name="map-pin" size="sm" /> {{ $location }}</span>@endif
                    <span>{{ number_format($followersCount) }} {{ \Illuminate\Support\Str::plural('follower', $followersCount) }}</span>
                    @if($averageRating !== null)
                        <span aria-label="Average rating {{ $averageRating }} out of 5 from {{ $reviewCount }} reviews">
                            ★ {{ number_format($averageRating, 1) }} ({{ $reviewCount }} {{ \Illuminate\Support\Str::plural('review', $reviewCount) }})
                        </span>
                    @endif
                </p>
            </div>
            <div class="eb-cluster iu-gap-var-space-2">
                @auth
                    <form method="POST" action="{{ route('organizers.follow.toggle', $organizer->id) }}">
                        @csrf
                        <button type="submit" class="eb-btn {{ $following ? 'eb-btn-secondary' : 'eb-btn-primary' }} eb-btn-sm"
                                aria-pressed="{{ $following ? 'true' : 'false' }}"
                                @if($following) title="You follow {{ $organizer->name }}. Click to unfollow." @endif>
                            {{ $following ? 'Following ✓ · Unfollow' : 'Follow' }}
                        </button>
                    </form>
                @else
                    <a href="{{ route('login') }}" class="eb-btn eb-btn-primary eb-btn-sm">Follow</a>
                @endauth
            </div>
        </div>
        <div class="eb-cluster iu-gap-var-space-2 iu-margin-top-var-space-3 iu-flex-wrap-wrap iu-align-items-center" aria-label="Calendar subscription">
            <span class="eb-help-text">Subscribe to every event:</span>
            <a href="{{ $webcalUrl }}" class="eb-btn eb-btn-ghost eb-btn-sm" title="Opens Apple Calendar or Outlook and keeps new events in sync">Apple / Outlook</a>
            <a href="https://calendar.google.com/calendar/r?cid={{ urlencode($webcalUrl) }}" target="_blank" rel="noopener noreferrer" class="eb-btn eb-btn-ghost eb-btn-sm">Google Calendar</a>
            <a href="{{ $feedUrl }}" class="eb-btn eb-btn-ghost eb-btn-sm" title="Download the calendar file">.ics file</a>
        </div>
        @if($bio !== '')
            <p class="iu-margin-var-space-3-0-0 iu-white-space-pre-line">{{ $bio }}</p>
        @endif
        @if($socialLinks !== [])
            <div class="eb-cluster iu-gap-var-space-3 iu-margin-top-var-space-3 iu-flex-wrap-wrap">
                @foreach($socialLinks as $network => $url)
                    <a href="{{ $url }}" target="_blank" rel="noopener noreferrer" class="eb-help-text iu-text-decoration-none">
                        {{ $networkLabels[$network] ?? ucfirst($network) }} ↗
                    </a>
                @endforeach
            </div>
        @endif
        @if(session('status'))
            <p class="eb-help-text iu-margin-var-space-3-0-0">{{ session('status') }}</p>
        @endif
    </section>

    @if($restaurant ?? null)
        @include('organizers.partials.restaurant')
    @endif

    @if($reviews->isNotEmpty())
        <h2 class="eb-text-section-title iu-margin-var-space-6-0-var-space-3">Reviews &amp; ratings</h2>
        <section class="eb-card eb-checkout-body iu-margin-bottom-var-space-3" aria-label="Rating breakdown">
            <div class="iu-display-flex iu-gap-var-space-5 iu-flex-wrap-wrap iu-align-items-center">
                <div>
                    <div class="iu-font-size-36px iu-font-weight-900 iu-line-height-1">{{ number_format($averageRating, 1) }}</div>
                    <div class="eb-help-text">{{ $reviewCount }} {{ \Illuminate\Support\Str::plural('review', $reviewCount) }}</div>
                </div>
                <div class="eb-stack iu-gap-4px iu-flex-1 iu-min-width-220px">
                    @foreach($ratingBreakdown as $stars => $count)
                        @php($share = $reviewCount > 0 ? round($count / $reviewCount * 100) : 0)
                        <div class="iu-display-flex iu-align-items-center iu-gap-var-space-2" data-rating-row="{{ $stars }}">
                            <span class="eb-help-text iu-width-28px">{{ $stars }} ★</span>
                            <span class="iu-flex-1 iu-height-8px iu-border-radius-4px iu-background-var-color-surface-2-rgba-127-127-127-0-18 iu-overflow-hidden" role="img" aria-label="{{ $count }} {{ \Illuminate\Support\Str::plural('review', $count) }} with {{ $stars }} {{ \Illuminate\Support\Str::plural('star', $stars) }}">
                                <span class="iu-display-block iu-height-100" style="width: {{ $share }}%; background: {{ $brandAccent ?? 'var(--color-accent)' }}"></span>
                            </span>
                            <span class="eb-help-text iu-width-28px iu-text-align-right">{{ $count }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>
        <div class="eb-stack iu-gap-var-space-3 iu-margin-bottom-var-space-5">
            @foreach($reviews as $review)
                <article class="eb-card eb-checkout-body iu-padding-var-space-3-var-space-4">
                    <div class="eb-cluster iu-gap-var-space-2 iu-flex-wrap-wrap">
                        <strong>{{ $review->reviewer_name }}</strong>
                        <span class="eb-badge eb-badge-success">★ {{ $review->rating }}</span>
                        <span class="eb-help-text">{{ $review->event_title }} · {{ \Illuminate\Support\Carbon::parse($review->created_at)->diffForHumans() }}</span>
                    </div>
                    @if($review->title)<p class="iu-margin-var-space-2-0-0 iu-font-weight-600">{{ $review->title }}</p>@endif
                    @if($review->body)<p class="eb-text-supporting iu-margin-var-space-1-0-0">{{ $review->body }}</p>@endif
                </article>
            @endforeach
        </div>
    @endif

    <h2 class="eb-text-section-title iu-margin-var-space-6-0-var-space-3">
        Upcoming events <span class="eb-help-text iu-font-weight-400">({{ $events->count() }})</span>
    </h2>

    @if($events->isEmpty())
        <section class="eb-card eb-checkout-body">
            <p class="eb-text-supporting iu-margin-0">No upcoming public events right now — follow {{ $organizer->name }} to hear when they publish one.</p>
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

    @if($pastEvents->isNotEmpty())
        <h2 class="eb-text-section-title iu-margin-var-space-6-0-var-space-3">
            Past events <span class="eb-help-text iu-font-weight-400">({{ $pastEvents->count() }})</span>
        </h2>
        <section class="eb-card eb-checkout-body" aria-label="Past events">
            <ul class="eb-stack iu-gap-var-space-2 iu-list-style-none iu-margin-0 iu-padding-0">
                @foreach($pastEvents as $pastEvent)
                    <li class="iu-display-flex iu-gap-var-space-3 iu-align-items-baseline iu-flex-wrap-wrap">
                        <span class="eb-badge eb-badge-info"><span class="eb-badge-dot" aria-hidden="true"></span><span>Past event</span></span>
                        <a class="iu-font-weight-600" href="{{ route('events.show', $pastEvent->id) }}">{{ $pastEvent->title }}</a>
                        <span class="eb-help-text">{{ $pastEvent->date_str ?: $pastEvent->event_date_iso }}@if($pastEvent->venue_name) · {{ $pastEvent->venue_name }}@endif</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
@endsection
