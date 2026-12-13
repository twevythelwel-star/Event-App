{{--
    A directory listing's page (decision 0015): a real public event EventBite lists from public information but does
    not host or sell. It says so at the top, names the real organizer, links the official page and the sources, shows
    when the facts were checked, and sends people to the organizer's own site for tickets. It has none of the hosted
    page's tickets, menu, cart, orders or reviews; the server refuses those routes too (EventPurchaseEligibility).
    Props: event (App\Models\Event, a directory listing), relatedEvents, pendingClaim (bool).
--}}
@extends('layouts.app')

@section('title', ($event->title ?? 'Event Details') . ' — EventBite')
@section('page-title', $event->title ?? 'Event Details')

@section('meta-description')
    {{ \App\Services\Seo\MetaDescriptionService::forEvent($event) }}
@endsection

@push('canonical')
    <x-canonical :url="route('events.show', $event->id)" />
@endpush

@php
    $schema = \App\Services\Seo\SchemaService::event($event);
    $verification = \App\Support\DirectoryListing::verification($event);
    $ticketLink = \App\Support\DirectoryListing::ticketLink($event);
    $sources = \App\Support\DirectoryListing::sourceUrls($event);
    $verifiedOn = \App\Support\DirectoryListing::verifiedOn($event);
    $price = \App\Support\DirectoryListing::price($event);
    $organizerName = trim((string) $event->source_organizer_name) ?: 'the organizer';
    $cover = $event->coverImage();
    $address = trim(implode(', ', array_filter([
        $event->venue_name, $event->street_address, $event->city,
        trim(implode(' ', array_filter([$event->state_code, $event->zip_code]))),
    ])));
    $statusNotes = ['postponed' => 'Postponed by the organizer', 'cancelled' => 'Cancelled by the organizer', 'sold_out' => 'Sold out, per the organizer'];
    $statusNote = $statusNotes[$event->directory_status] ?? null;
@endphp

@push('head')
    @if($schema !== null)
        <script type="application/ld+json">
            {!! $schema !!}
        </script>
    @endif
    <script type="application/ld+json">
        {!! \App\Services\Seo\SchemaService::breadcrumb([
            ['name' => 'Home', 'url' => route('home')],
            ['name' => 'Events', 'url' => route('events.index')],
            ['name' => $event->title, 'url' => route('events.show', $event->id)],
        ]) !!}
    </script>
@endpush

@section('content')
<div class="event-detail-root" id="event-detail-page" data-listing-source="directory">
    <div class="detail-hero">
        <x-responsive-image :image="$cover" :alt="$cover->alt" class="detail-hero-img" sizes="100vw" :eager="true"
            :fit="$cover->generated ? 'contain' : 'cover'" />
        <div class="detail-hero-overlay"></div>
        <x-image-label :image="$cover" corner="top-left" />
        <div class="detail-hero-nav">
            <a href="{{ route('events.index') }}" class="btn-glass" id="btn-back-to-discovery">
                <x-icon name="arrow-left" size="sm" />
                <span>Back to All Events</span>
            </a>
        </div>
    </div>

    <x-alert type="info" class="iu-margin-top-var-space-4" id="directory-listing-notice">
        <strong>{{ \App\Support\DirectoryListing::LABEL }}.</strong>
        This event is run by {{ $organizerName }}. EventBite does not sell its tickets or take orders for it.
    </x-alert>

    <div class="detail-main-layout">
        <div class="iu-display-flex iu-flex-direction-column iu-gap-28px">
            <div class="card-navy iu-position-relative iu-display-flex iu-flex-direction-column iu-gap-18px">
                <div>
                    <div class="iu-display-flex iu-gap-8px iu-flex-wrap-wrap iu-margin-bottom-12px">
                        <span class="eb-badge eb-badge-info iu-text-transform-uppercase iu-letter-spacing-0-04em">{{ $event->category ?: 'Event' }}</span>
                        <span class="eb-badge eb-badge-warning" id="directory-label">{{ \App\Support\DirectoryListing::LABEL }}</span>
                        @if($verification)
                            <span class="eb-badge {{ $verification->hasConfirmedDate() ? 'eb-badge-success' : 'eb-badge-warning' }}" id="directory-verification">{{ $verification->label() }}</span>
                        @endif
                        @if($statusNote)
                            <span class="eb-badge eb-badge-error">{{ $statusNote }}</span>
                        @endif
                    </div>
                    <h1 class="iu-font-size-clamp-1-6rem-2-5vw-2-1rem iu-font-weight-900 iu-color-var-color-legacy-heading iu-line-height-1-2 iu-margin-0-0-8px">{{ $event->title }}</h1>
                    <p class="iu-font-size-14px iu-color-var-color-text-secondary iu-margin-0">
                        Organized by
                        @if(\App\Support\DirectoryListing::isWebUrl((string) $event->source_organizer_url))
                            <a href="{{ $event->source_organizer_url }}" rel="noopener nofollow" target="_blank" class="iu-color-var-color-accent">{{ $organizerName }} ↗</a>
                        @else
                            {{ $organizerName }}
                        @endif
                    </p>
                </div>

                <div class="detail-well iu-display-grid iu-grid-template-columns-repeat-auto-fit-minmax-220px-1fr iu-gap-16px" id="venue-information">
                    <div class="iu-display-flex iu-gap-12px iu-align-items-flex-start">
                        <x-icon name="calendar" size="lg" />
                        <div>
                            <div class="iu-font-size-10px iu-text-transform-uppercase iu-color-var-color-text-muted iu-font-weight-700">Date &amp; Time</div>
                            <div class="iu-font-size-14px iu-font-weight-800 iu-color-var-color-legacy-heading iu-margin-top-2px" id="directory-date">{{ \App\Support\DirectoryListing::dateText($event) }}</div>
                            @if(! \App\Support\DirectoryListing::isUndated($event) && $event->time_str)
                                <div class="iu-font-size-12px iu-color-var-color-text-secondary iu-margin-top-2px">{{ $event->time_str }}@if($event->timezone) ({{ $event->timezone }})@endif</div>
                            @endif
                            @if(\App\Support\DirectoryListing::isTentative($event))
                                <div class="iu-font-size-12px iu-color-var-color-text-secondary iu-margin-top-2px">The organizer has not confirmed this date. Check their site before you plan around it.</div>
                            @endif
                        </div>
                    </div>
                    @if($address !== '')
                        <div class="iu-display-flex iu-gap-12px iu-align-items-flex-start">
                            <x-icon name="map-pin" size="lg" />
                            <div>
                                <div class="iu-font-size-10px iu-text-transform-uppercase iu-color-var-color-text-muted iu-font-weight-700">Location</div>
                                <div class="iu-font-size-14px iu-font-weight-800 iu-color-var-color-legacy-heading iu-margin-top-2px">{{ $address }}</div>
                            </div>
                        </div>
                    @endif
                </div>

                @if($event->summary || $event->description)
                    <div class="iu-font-size-14px iu-color-var-color-text-secondary iu-line-height-1-6">
                        <p class="iu-margin-0">{{ $event->summary ?: $event->description }}</p>
                        @if(\App\Support\DirectoryListing::isWebUrl((string) $event->description_source_url))
                            <p class="iu-font-size-12px iu-margin-6px-0-0">Summary written by EventBite from <a href="{{ $event->description_source_url }}" rel="noopener nofollow" target="_blank" class="iu-color-var-color-accent">the organizer’s description ↗</a>.</p>
                        @endif
                    </div>
                @endif

                <div class="iu-font-size-12px iu-color-var-color-text-secondary" id="directory-sources">
                    @if($sources !== [])
                        <p class="iu-margin-0">
                            Source:
                            @foreach($sources as $source)
                                <a href="{{ $source }}" rel="noopener nofollow" target="_blank" class="iu-color-var-color-accent">{{ parse_url($source, PHP_URL_HOST) }} ↗</a>@if(! $loop->last), @endif
                            @endforeach
                        </p>
                    @endif
                    @if($verifiedOn)
                        <p class="iu-margin-4px-0-0">Verified on {{ $verifiedOn }}. Details can change: the organizer’s site has the final word.</p>
                    @endif
                </div>
            </div>
        </div>

        <aside class="card-navy iu-display-flex iu-flex-direction-column iu-gap-12px" aria-label="Tickets" id="directory-tickets">
            @if($price)
                <p class="iu-margin-0 iu-font-size-15px iu-font-weight-800 iu-color-var-color-legacy-heading" id="directory-price">
                    <a href="{{ $price['url'] }}" rel="noopener nofollow" target="_blank" class="iu-color-inherit">{{ $price['text'] }} ↗</a>
                </p>
            @endif
            @if($ticketLink)
                <a href="{{ $ticketLink['url'] }}" rel="noopener nofollow" target="_blank" class="eb-btn eb-btn-primary" id="directory-ticket-link">{{ $ticketLink['label'] }} ↗</a>
            @endif
            <p class="iu-margin-0 iu-font-size-12px iu-color-var-color-text-secondary">{{ \App\Support\DirectoryListing::PURCHASE_MESSAGE }}</p>
            <div class="iu-font-size-12px iu-color-var-color-text-secondary" id="directory-claim">
                @if($pendingClaim)
                    Your claim for this event is waiting for review.
                @else
                    Is this your event? <a href="{{ route('events.claims.create', $event->id) }}" class="iu-color-var-color-accent">Claim it</a> to run it on EventBite.
                @endif
            </div>
        </aside>
    </div>

    @if(($relatedEvents ?? collect())->isNotEmpty())
        <section class="eb-related-events" aria-labelledby="related-events-heading">
            <div class="eb-home-section-head">
                <h2 id="related-events-heading" class="eb-text-section-title eb-m-0">You may also like</h2>
                <a class="eb-text-label" href="{{ route('events.index') }}">Browse all events →</a>
            </div>
            <div class="eb-grid-4">
                @foreach($relatedEvents as $related)
                    <x-event-card :event="$related" :heading-level="3" />
                @endforeach
            </div>
        </section>
    @endif
</div>
@endsection
