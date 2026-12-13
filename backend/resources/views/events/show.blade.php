@extends('layouts.app')

@section('title', ($event->title ?? 'Event Details') . ' — EventBite')
@section('page-title', $event->title ?? 'Event Details')

@section('meta-description')
    {{ \App\Services\Seo\MetaDescriptionService::forEvent($event) }}
@endsection

@push('canonical')
    <x-canonical :url="route('events.show', $event->id)" />
@endpush

@push('head')
<x-preload-image :image="$event->coverImage()" sizes="100vw" />
    <script type="application/ld+json">
        {!! \App\Services\Seo\SchemaService::event($event) !!}
    </script>
    <script type="application/ld+json">
        {!! \App\Services\Seo\SchemaService::breadcrumb([
            ['name' => 'Home', 'url' => route('home')],
            ['name' => 'Events', 'url' => route('events.index')],
            ['name' => $event->title, 'url' => route('events.show', $event->id)],
        ]) !!}
    </script>
@endpush

@push('breadcrumbs')
    <x-breadcrumbs :items="[
        ['name' => 'Home', 'url' => route('home')],
        ['name' => 'Events', 'url' => route('events.index')],
        ['name' => $event->title, 'url' => route('events.show', $event->id)],
    ]" />
@endpush

@section('content')
@php
    $currency ??= ($event->currency ?: \App\Support\Currency::defaultCode());
    $tiers ??= \App\Services\Checkout\TicketTierCatalog::sellable($event);
    $menu ??= $event->menuItems->where('is_active', true)->sortBy('sort_order')->values();
    $availability ??= \App\Support\EventListing::availability($event);
    $fromPriceText ??= \App\Support\EventListing::fromPriceText($event);
    $canOrder ??= (in_array($availability['key'], ['on_sale', 'food'], true) || ($event->isOrderingAllowed() && $menu->isNotEmpty() && $event->supports_food_ordering));
    $paymentMethods ??= \App\Services\Checkout\PaymentOptions::forEvent($event);
    $chargeRules ??= (new \App\Services\Pricing\ChargeCalculator())->applicableRules($event);
    $packagingFeeMinor ??= ($menu->isNotEmpty() ? (int) $event->packaging_fee_minor : 0);
    $policy ??= \App\Models\HostPaymentPolicy::where('organizer_id', $event->organizer_id)->first();
    $eventQr ??= null;
    // A cancelled or finished event sells nothing, whatever its tiers and menu say; the server refuses it too (decision 0014).
    $purchasesClosed ??= \App\Services\Events\EventPurchaseEligibility::isClosed($event);
    $canOrder = $canOrder && ! $purchasesClosed;
@endphp

    {{-- Event detail page styles live in public/css/07-page-specific.css and 08-button-variants.css. --}}

<div class="event-detail-root" id="event-detail-page">
    <!-- Toast Notification -->
    <div class="iu-display-none iu-position-fixed iu-top-24px iu-left-50 iu-transform-translatex-50 iu-background-color-var-color-surface-elevated iu-color-var-color-legacy-heading iu-padding-12px-24px iu-border-radius-9999px iu-box-shadow-0-10px-30px-rgba-0-0-0-0-5 iu-border-1px-solid-rgba-255-255-255-0-15 iu-z-index-9999 iu-font-size-14px iu-font-weight-600" id="detail-toast"></div>

    <!-- 1. Cinematic Hero Section -->
    <div class="detail-hero">
        @php
            $cover = $event->coverImage();
            $heroImg = $cover->src;
            // A photograph (the host's flyer, or a labelled library photo) fills the banner; generated artwork is shown whole.
            $isPhoto = $event->hasFlyer() || $cover->illustrative;
        @endphp
        {{-- A generated flyer is text, so it is shown whole rather than cropped; uploaded artwork fills the banner,
             at the size the screen needs and cropped around the host's focal point. Behind a whole flyer, a blurred
             copy of the same artwork fills the full width. --}}
        @unless($isPhoto)
            <img src="{{ $heroImg }}" alt="" aria-hidden="true" class="detail-hero-backdrop" width="{{ $cover->width ?? 1200 }}" height="{{ $cover->height ?? 675 }}" loading="lazy" decoding="async">
        @endunless
        <x-responsive-image :image="$cover" :alt="$event->hasFlyer() ? ($event->flyer_alt_text ?: $event->title) : $cover->alt" class="detail-hero-img" sizes="100vw" :eager="true"
            :fit="$isPhoto ? 'cover' : 'contain'"
            :style="$isPhoto ? '' : 'background: transparent; filter: drop-shadow(0 18px 40px rgba(0,0,0,.5));'" />
        <div class="detail-hero-overlay"></div>
        <x-image-label :image="$cover" corner="top-left" />

        <!-- Floating Top Navigation -->
        <div class="detail-hero-nav">
            <a href="{{ route('events.index') }}" class="btn-glass" id="btn-back-to-discovery">
                <x-icon name="arrow-left" size="sm" />
                <span>Back to All Events</span>
            </a>

            <div class="eb-share-cluster" role="group" aria-label="Share this event">
                <button type="button" class="icon-glass-btn" data-csp-click="shareCurrentEvent" title="Share Event" aria-label="Share this event">
                    <x-icon name="share" size="sm" />
                </button>
                @php
                    $shareUrl = urlencode(url()->current());
                    $shareTitle = urlencode(($event->title ?? 'Event') . ' — EventBite');
                @endphp
                <a href="https://wa.me/?text={{ $shareTitle }}%20{{ $shareUrl }}" target="_blank" rel="noopener noreferrer" class="icon-glass-btn" title="Share on WhatsApp" aria-label="Share on WhatsApp">
                    <x-icon name="whatsapp" size="sm" />
                </a>
                <a href="mailto:?subject={{ $shareTitle }}&body={{ $shareUrl }}" class="icon-glass-btn" title="Share by email" aria-label="Share by email">
                    <x-icon name="mail" size="sm" />
                </a>
                <button type="button" class="icon-glass-btn" data-csp-click="copyEventLink" title="Copy link" aria-label="Copy event link">
                    <x-icon name="link" size="sm" />
                </button>
            </div>
        </div>
    </div>

    @if($purchasesClosed)
        <x-alert type="info" class="iu-margin-top-var-space-4" id="event-purchases-closed">{{ \App\Services\Events\EventPurchaseEligibility::messageFor($event) }}</x-alert>
    @endif

    <!-- 2. Main Content Layout (Desktop: Left Info / Right Sticky Ticket Panel) -->
    <div class="detail-main-layout">
        <!-- LEFT COLUMN: Metadata, Tabs, Media Gallery & Organizer -->
        <div class="iu-display-flex iu-flex-direction-column iu-gap-28px">
            <!-- Event Title, Description, Highlights & Venue Information -->
            <div class="card-navy iu-position-relative iu-display-flex iu-flex-direction-column iu-gap-18px">
                <div>
                    <div class="iu-display-flex iu-gap-8px iu-flex-wrap-wrap iu-margin-bottom-12px">
                        <span class="eb-badge eb-badge-info iu-text-transform-uppercase iu-letter-spacing-0-04em">
                            {{ $event->category ?: 'Event' }}
                        </span>
                        @foreach($event->traditionLabels() as $tradition)
                            <a class="iu-border-1px-solid-rgba-255-255-255-0-24 iu-background-rgba-255-255-255-0-05 iu-color-var-color-text-primary iu-font-size-11px iu-font-weight-700 iu-padding-3px-11px iu-border-radius-9999px iu-text-decoration-none" href="{{ route('events.index', ['q' => $tradition]) }}">{{ $tradition }}</a>
                        @endforeach
                        @php $heroTone = ['success' => 'eb-badge-success', 'danger' => 'eb-badge-error', 'warning' => 'eb-badge-warning'][$availability['tone']] ?? 'eb-badge-info'; @endphp
                        <span class="eb-badge {{ $heroTone }}">
                            <span class="eb-badge-dot" aria-hidden="true"></span>
                            <span>{{ $availability['label'] }}</span>
                        </span>
                        @if($event->is_ordering_open)
                            <span class="eb-badge eb-badge-accent">
                                <span aria-hidden="true">✓</span> Taking orders
                            </span>
                        @endif
                        @if(in_array($event->event_format, ['virtual', 'hybrid'], true))
                            <span class="eb-badge eb-badge-info">
                                {{ $event->event_format === 'hybrid' ? 'Hybrid · Venue + Livestream' : 'Online Event' }}
                            </span>
                        @endif
                    </div>

                    <h1 class="iu-font-size-clamp-1-6rem-2-5vw-2-1rem iu-font-weight-900 iu-color-var-color-legacy-heading iu-line-height-1-2 iu-margin-0-0-8px iu-letter-spacing-0-02em">
                        {{ $event->title }}
                    </h1>

                    @if(isset($availableTranslations) && $availableTranslations->isNotEmpty())
                        <nav aria-label="Event languages" class="eb-cluster iu-gap-6px iu-margin-8px-0-0">
                            <a href="{{ route('events.show', $event->id) }}" class="eb-badge {{ $activeLang ? 'eb-badge-info' : 'eb-badge-accent' }} iu-text-decoration-none">English</a>
                            @foreach($availableTranslations->keys() as $lang)
                                <a href="{{ route('events.show', $event->id) }}?lang={{ $lang }}" class="eb-badge {{ $activeLang === $lang ? 'eb-badge-accent' : 'eb-badge-info' }} iu-text-decoration-none" @if($activeLang === $lang) aria-current="true" @endif>{{ strtoupper($lang) }}</a>
                            @endforeach
                            @if($activeLang)<span class="eb-help-text iu-font-size-0-75rem">Translated content</span>@endif
                        </nav>
                    @endif

                    @if(!empty($event->tagline))
                        <p class="iu-font-size-15px iu-color-var-color-text-secondary iu-line-height-1-5 iu-margin-0 iu-font-weight-600">
                            {{ $event->tagline }}
                        </p>
                    @endif

                    @if(($ratingSummary['count'] ?? 0) > 0 || ($attendeeCount ?? 0) > 0)
                        <p class="iu-font-size-13px iu-color-var-color-text-secondary iu-margin-8px-0-0">
                            @if(($ratingSummary['count'] ?? 0) > 0)
                                <strong class="iu-color-var-color-warning-text-f59e0b">★ {{ number_format($ratingSummary['average'], 1) }}</strong>
                                · {{ $ratingSummary['count'] }} {{ \Illuminate\Support\Str::plural('review', $ratingSummary['count']) }}
                                · <a class="iu-color-var-color-accent" href="#reviews">Read reviews</a>
                            @endif
                            @if(($attendeeCount ?? 0) > 0)
                                @if(($ratingSummary['count'] ?? 0) > 0)·@endif
                                <strong>{{ number_format($attendeeCount) }}</strong> {{ \Illuminate\Support\Str::plural('person', $attendeeCount) }} going
                            @endif
                        </p>
                    @endif
                </div>

                <!-- Date & Venue Primary Info -->
                @php
                    $fullAddress = trim(implode(', ', array_filter([
                        $event->street_address,
                        $event->city,
                        trim(implode(' ', array_filter([$event->state_code, $event->zip_code]))),
                    ]))) ?: $event->venue_address;
                    $venueTypeLabel = $event->venue_type ? (\App\Models\Event::VENUE_TYPES[$event->venue_type] ?? $event->venue_type) : null;
                @endphp
                <div class="detail-well iu-display-grid iu-grid-template-columns-repeat-auto-fit-minmax-220px-1fr iu-gap-16px" id="venue-information">
                    <div class="iu-display-flex iu-gap-12px iu-align-items-flex-start">
                        <x-icon name="calendar" size="lg" />
                        <div>
                            <div class="iu-font-size-10px iu-text-transform-uppercase iu-color-var-color-text-muted iu-font-weight-700 iu-letter-spacing-0-05em">Date &amp; Time</div>
                            <div class="iu-font-size-14px iu-font-weight-800 iu-color-var-color-legacy-heading iu-margin-top-2px">
                                {{ $event->date_str ?: ($event->event_date_iso ? \Illuminate\Support\Carbon::parse($event->event_date_iso)->format('l, F j, Y') : 'Date TBA') }}
                            </div>
                            <div class="iu-font-size-12px iu-color-var-color-text-secondary iu-margin-top-2px">
                                {{ $event->time_str ?: 'Time to be announced' }}@if($event->timezone) ({{ $event->timezone }})@endif
                            </div>
                            @php
                                $countdownDate = $event->event_date_iso;
                                $daysUntil = $countdownDate ? (int) now()->startOfDay()->diffInDays(\Illuminate\Support\Carbon::parse($countdownDate)->startOfDay(), false) : null;
                            @endphp
                            @if($daysUntil !== null && $daysUntil >= 0 && $daysUntil <= 60)
                                <div class="iu-font-size-11px iu-color-var-color-accent iu-font-weight-700 iu-margin-top-3px">
                                    {{ $daysUntil === 0 ? 'Today' : ($daysUntil === 1 ? 'Tomorrow' : "In {$daysUntil} days") }}
                                </div>
                            @endif
                            @if($event->doors_open_time)
                                <div class="iu-font-size-11px iu-color-var-color-accent iu-font-weight-600 iu-margin-top-3px">
                                    Doors open: {{ $event->doors_open_time }}
                                </div>
                            @endif
                        </div>
                    </div>

                    <div class="iu-display-flex iu-gap-12px iu-align-items-flex-start">
                        <x-icon name="map-pin" size="lg" />
                        <div>
                            <div class="iu-font-size-10px iu-text-transform-uppercase iu-color-var-color-text-muted iu-font-weight-700 iu-letter-spacing-0-05em">Venue &amp; Location</div>
                            <div class="iu-font-size-14px iu-font-weight-800 iu-color-var-color-legacy-heading iu-margin-top-2px">
                                {{ $event->venue_name ?: 'Venue to be announced' }}
                                @if($event->venue_building_name)
                                    <span class="iu-font-weight-600 iu-color-var-color-text-secondary"> · {{ $event->venue_building_name }}</span>
                                @endif
                            </div>
                            @if($fullAddress)
                                <div class="iu-font-size-12px iu-color-var-color-text-secondary iu-margin-top-2px">
                                    {{ $fullAddress }}
                                </div>
                            @endif
                            @if($venueTypeLabel)
                                <div class="iu-font-size-11px iu-color-var-color-text-muted iu-margin-top-3px">
                                    {{ $venueTypeLabel }}
                                </div>
                            @endif
                            @if(in_array($event->event_format, ['virtual', 'hybrid'], true))
                                <div class="iu-font-size-12px iu-color-var-color-accent iu-font-weight-600 iu-margin-top-4px">
                                    Joining link unlocked on your ticket after registration
                                </div>
                            @endif
                            @if($event->latitude !== null && $event->longitude !== null && $event->location_verified_at !== null)
                                @php
                                    $mapPreviewUrl = app(\App\Services\Events\MapLocationService::class)->previewUrl((float) $event->latitude, (float) $event->longitude);
                                    $directionsUrl = \App\Services\Events\MapLocationService::directionsUrl((float) $event->latitude, (float) $event->longitude);
                                @endphp
                                <div class="iu-margin-top-6px iu-display-flex iu-flex-wrap-wrap iu-gap-12px iu-align-items-center">
                                    <a class="iu-font-size-11px iu-font-weight-700 iu-color-var-color-accent iu-text-decoration-none" href="https://www.openstreetmap.org/?mlat={{ urlencode((string) $event->latitude) }}&mlon={{ urlencode((string) $event->longitude) }}#map=16/{{ urlencode((string) $event->latitude) }}/{{ urlencode((string) $event->longitude) }}" target="_blank" rel="noopener">
                                        View verified map location ↗
                                    </a>
                                    <a class="iu-font-size-11px iu-font-weight-700 iu-color-var-color-text-secondary iu-text-decoration-underline" href="{{ $directionsUrl }}" target="_blank" rel="noopener">
                                        Get directions ↗
                                    </a>
                                </div>
                                @if($mapPreviewUrl)
                                    <figure class="eb-map-preview iu-margin-top-8px">
                                        <img src="{{ $mapPreviewUrl }}" alt="Map preview of {{ $event->venue_name ?: $event->title }}" width="640" height="320" loading="lazy">
                                    </figure>
                                @endif
                            @endif
                        </div>
                    </div>
                </div>

                {{-- Add to calendar: .ics for Apple/Android, plus Google and Outlook deep links. --}}
                @if($event->starts_at || $event->event_date_iso)
                    <div class="detail-highlight-pill iu-display-flex iu-align-items-center iu-gap-10px iu-flex-wrap-wrap">
                        <span class="detail-highlight-label"><x-icon name="calendar" size="sm" /> Add to calendar</span>
                        <span class="detail-highlight-value iu-display-flex iu-gap-12px iu-flex-wrap-wrap iu-font-weight-600">
                            <a href="{{ route('events.calendar.google', $event->id) }}" rel="noopener">Google</a>
                            <a href="{{ route('events.calendar.outlook', $event->id) }}" rel="noopener">Outlook</a>
                            <a href="{{ route('events.calendar.ics', $event->id) }}">Apple / .ics</a>
                        </span>
                    </div>
                @endif

                @php $venuePhotos = $event->visiblePhotos('venue'); @endphp
                @if($venuePhotos->isNotEmpty())
                    {{-- The host's own photos of the venue: what the place looks like on arrival. --}}
                    <ul class="eb-venue-photos" aria-label="Photos of the venue">
                        @foreach($venuePhotos as $photo)
                            <li><x-responsive-image :image="$photo->responsiveImage()" :alt="$photo->alt_text" sizes="(min-width: 768px) 240px, 70vw" /></li>
                        @endforeach
                    </ul>
                @endif

                @if($event->venue_instructions || $event->parking_information || $event->accessibility_information)
                    <div class="iu-display-grid iu-grid-template-columns-repeat-auto-fit-minmax-200px-1fr iu-gap-10px">
                        @if($event->venue_instructions)
                            <div class="detail-highlight-pill">
                                <span class="detail-highlight-label">Arrival &amp; Entry</span>
                                <span class="detail-highlight-value iu-font-weight-500 iu-font-size-12px">{{ $event->venue_instructions }}</span>
                            </div>
                        @endif
                        @if($event->parking_information)
                            <div class="detail-highlight-pill">
                                <span class="detail-highlight-label">Parking</span>
                                <span class="detail-highlight-value iu-font-weight-500 iu-font-size-12px">{{ $event->parking_information }}</span>
                            </div>
                        @endif
                        @if($event->accessibility_information)
                            <div class="detail-highlight-pill">
                                <span class="detail-highlight-label">Accessibility</span>
                                <span class="detail-highlight-value iu-font-weight-500 iu-font-size-12px">{{ $event->accessibility_information }}</span>
                            </div>
                        @endif
                    </div>
                @endif

                @if(isset($parkingAreas) && $parkingAreas->isNotEmpty())
                    <div class="iu-padding-top-4px iu-border-top-1px-solid-var-color-border" id="event-parking">
                        <h2 class="eb-text-section-title iu-margin-0-0-8px">Parking</h2>
                        <ul class="iu-list-style-none iu-margin-0 iu-padding-0 iu-display-grid iu-gap-8px">
                            @foreach($parkingAreas as $area)
                                <li class="detail-highlight-pill iu-align-items-flex-start">
                                    <span class="detail-highlight-value iu-font-weight-600 iu-font-size-13px">
                                        {{ $area->label }}
                                        @if($area->capacity) <span class="iu-font-weight-400 iu-color-var-color-text-secondary">· {{ number_format($area->capacity) }} spaces</span>@endif
                                        @if($area->is_accessible) <span class="eb-badge eb-badge-success iu-margin-left-4px">Accessible</span>@endif
                                    </span>
                                    <span class="detail-highlight-value iu-font-weight-500 iu-font-size-12px iu-color-var-color-text-secondary">
                                        {{ $area->fee_minor === null ? 'Fee not stated' : ($area->fee_minor === 0 ? 'Free parking' : \App\Support\Money::formatMinor($area->fee_minor, $currency).' parking') }}
                                        @if($area->notes) — {{ $area->notes }}@endif
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <!-- Event Description -->
                @if($event->summary || $event->description)
                    <div class="iu-padding-top-4px iu-border-top-1px-solid-var-color-border" id="event-description">
                        <h2 class="eb-text-section-title iu-margin-0-0-8px">Event Description</h2>
                        @if($event->summary && $event->summary !== $event->description)
                            <p class="iu-font-size-14px iu-font-weight-600 iu-color-var-color-text-primary iu-line-height-1-55 iu-margin-0-0-8px">{{ $event->summary }}</p>
                        @endif
                        @if($event->description)
                            <p class="iu-font-size-13-5px iu-color-var-color-text-secondary iu-line-height-1-65 iu-margin-0 iu-white-space-pre-line">{{ $event->description }}</p>
                        @endif
                    </div>
                @endif

                <!-- Event Highlights (derived strictly from populated event attributes) -->
                @php
                    $formatLabels = ['in_person' => 'In-Person Event', 'virtual' => 'Virtual / Online', 'hybrid' => 'Hybrid (In-Person + Online)'];
                    $ageLabels = ['all_ages' => 'All Ages Welcome', '18_plus' => '18+ Only', '21_plus' => '21+ Only', 'family_friendly' => 'Family Friendly'];
                    $dressLabels = ['casual' => 'Casual', 'smart_casual' => 'Smart Casual', 'island_chic' => 'Island Chic', 'semi_formal' => 'Semi-Formal', 'formal' => 'Formal / Black Tie', 'costume' => 'Themed / Costume'];
                    $highlights = array_filter([
                        'Format' => $event->event_format ? ($formatLabels[$event->event_format] ?? ucfirst(str_replace('_', ' ', (string) $event->event_format))) : null,
                        'Category' => $event->category ?: null,
                        'Traditions' => $event->traditionLabels() !== [] ? implode(', ', $event->traditionLabels()) : null,
                        'Food Service' => ($event->food_service_start_time && $event->food_service_end_time)
                            ? ($event->food_service_start_time . ' – ' . $event->food_service_end_time)
                            : ($event->supports_food_ordering && $menu->isNotEmpty() ? ($menu->count() . ' menu items available') : null),
                        'Age Policy' => $event->age_restriction ? ($ageLabels[$event->age_restriction] ?? ucfirst(str_replace('_', ' ', (string) $event->age_restriction))) : null,
                        'Dress Code' => $event->dress_code ? ($dressLabels[$event->dress_code] ?? ucfirst(str_replace('_', ' ', (string) $event->dress_code))) : null,
                        'Alcohol Service' => $event->serves_alcohol ? 'Served (21+ valid ID required)' : null,
                        'Starting Price' => $fromPriceText ?: null,
                    ]);
                @endphp
                @if($highlights !== [])
                    <div class="iu-padding-top-4px iu-border-top-1px-solid-var-color-border" id="event-highlights">
                        <h2 class="eb-text-section-title iu-margin-0-0-10px">Event Highlights</h2>
                        <div class="detail-highlights-grid">
                            @foreach($highlights as $hLabel => $hValue)
                                <div class="detail-highlight-pill">
                                    <span class="detail-highlight-label">{{ $hLabel }}</span>
                                    <span class="detail-highlight-value">{{ $hValue }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>

            <!-- 3. Section Switcher Tabs (Tickets · Food · Details) -->
            <div>
                <div class="section-tab-nav" role="tablist" aria-label="Event sections" id="event-section-tabs">
                    <button type="button" class="section-tab-btn active" id="tab-tickets-btn" role="tab" aria-selected="true" aria-controls="pane-tickets" tabindex="0" data-csp-click="switchSection" data-csp-args='["tickets"]'>
                        <x-icon name="ticket" size="sm" />
                        <span>Tickets &amp; Passes</span>
                    </button>
                    <button type="button" class="section-tab-btn" id="tab-food-btn" role="tab" aria-selected="false" aria-controls="pane-food" tabindex="-1" data-csp-click="switchSection" data-csp-args='["food"]'>
                        <x-icon name="utensils" size="sm" />
                        <span>Food &amp; Dining ({{ $menu->count() }})</span>
                    </button>
                    <button type="button" class="section-tab-btn" id="tab-details-btn" role="tab" aria-selected="false" aria-controls="pane-details" tabindex="-1" data-csp-click="switchSection" data-csp-args='["details"]'>
                        <x-icon name="file-text" size="sm" />
                        <span>Event Guide &amp; Policies</span>
                    </button>
                </div>

                <!-- TAB 1: TICKETS & MENU PREVIEW (host-configured types from TicketTierCatalog + dish previews) -->
                <div class="tab-pane active" id="pane-tickets" role="tabpanel" aria-labelledby="tab-tickets-btn" tabindex="0">
                    @if(empty($tiers))
                        <div class="card-navy iu-text-align-center iu-padding-36px-20px">
                            <h3 class="iu-font-size-16px iu-font-weight-700 iu-color-var-color-legacy-heading iu-margin-0-0-6px">No tickets on sale</h3>
                            <p class="iu-font-size-13px iu-color-var-color-text-secondary iu-margin-0">
                                {{ $menu->isNotEmpty() ? 'This event sells food only. See the Food tab.' : 'The organizer hasn’t put tickets on sale yet.' }}
                            </p>
                        </div>
                    @else
                        <div class="iu-display-flex iu-flex-direction-column iu-gap-14px">
                            @foreach($tiers as $tier)
                                <div class="tier-option-card">
                                    <div class="iu-min-width-0">
                                        <div class="iu-display-flex iu-align-items-center iu-gap-8px iu-flex-wrap-wrap">
                                            <h3 class="iu-font-size-16px iu-font-weight-800 iu-color-var-color-legacy-heading iu-margin-0">{{ $tier['name'] }}</h3>
                                            @if(!empty($tier['category']))
                                                <span class="eb-badge eb-badge-purple">{{ $tier['category'] }}</span>
                                            @endif
                                        </div>
                                        @if($tier['description'])<p class="iu-font-size-13px iu-color-var-color-text-secondary iu-margin-6px-0-0 iu-line-height-1-45">{{ $tier['description'] }}</p>@endif
                                        <div class="iu-margin-top-10px iu-display-flex iu-flex-wrap-wrap iu-align-items-center iu-gap-8px">
                                            <x-tier-availability :tier="$tier" />
                                            @if(!empty($tier['max_per_order']))
                                                <span class="iu-font-size-11px iu-color-var-color-text-muted">Up to {{ (int) $tier['max_per_order'] }} per order</span>
                                            @endif
                                        </div>
                                    </div>
                                    <div class="iu-text-align-right iu-flex-shrink-0 iu-display-flex iu-flex-direction-column iu-align-items-flex-end iu-gap-6px">
                                        <div class="iu-font-size-21px iu-font-weight-900 iu-color-var-color-legacy-heading iu-font-variant-numeric-tabular-nums">{{ \App\Support\Money::formatMinor($tier['price_minor'], $tier['currency']) }}</div>
                                        <div class="iu-font-size-11px iu-color-var-color-text-muted">per ticket</div>
                                        @if($canOrder && !empty($tier['on_sale']))
                                            <a href="{{ auth()->check() ? route('checkout.tickets', $event) : route('guest.checkout.show', $event) }}" class="eb-btn eb-btn-secondary eb-btn-sm iu-margin-top-4px iu-font-size-12px iu-padding-6px-12px">
                                                Select
                                            </a>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    @if($menu->isNotEmpty())
                        <div class="card-navy iu-margin-top-22px" id="menu-preview">
                            <div class="iu-display-flex iu-justify-content-space-between iu-align-items-center iu-gap-12px iu-flex-wrap-wrap iu-margin-bottom-14px">
                                <div>
                                    <h3 class="iu-font-size-16px iu-font-weight-800 iu-color-var-color-legacy-heading iu-margin-0">Menu Preview</h3>
                                    <p class="iu-font-size-12px iu-color-var-color-text-secondary iu-margin-2px-0-0">
                                        {{ $menu->count() }} {{ \Illuminate\Support\Str::plural('item', $menu->count()) }} prepared for this event
                                    </p>
                                </div>
                                <button type="button" data-csp-click="switchSection" data-csp-args='["food"]' class="btn-glass iu-font-size-12px iu-padding-7px-14px">
                                    <x-icon name="utensils" size="sm" />
                                    <span>View full menu ({{ $menu->count() }})</span>
                                </button>
                            </div>
                            <div class="menu-grid">
                                @foreach($menu->take(4) as $previewItem)
                                    <x-food-card :item="$previewItem" :currency="$currency" />
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>

                <!-- TAB 2: FOOD & DINING (active menu items with dish photography) -->
                <div class="tab-pane" id="pane-food" role="tabpanel" aria-labelledby="tab-food-btn" tabindex="0">
                    @if($fundraising ?? null)
                        @php $pct = min(100, $fundraising['goal_minor'] > 0 ? round($fundraising['raised_minor'] / $fundraising['goal_minor'] * 100) : 0); @endphp
                        <div class="card-navy iu-margin-bottom-16px iu-padding-18px-20px">
                            <div class="eb-cluster iu-justify-content-space-between iu-flex-wrap-wrap iu-gap-8px">
                                <div>
                                    <p class="iu-font-size-13px iu-font-weight-700 iu-color-var-color-legacy-heading iu-margin-0">
                                        {{ $event->fundraising_label ?: 'Community fundraiser' }}
                                    </p>
                                    <p class="iu-font-size-12px iu-color-var-color-text-secondary iu-margin-4px-0-0">
                                        {{ \App\Support\Money::formatMinor($fundraising['raised_minor'], $currency) }} raised of {{ \App\Support\Money::formatMinor($fundraising['goal_minor'], $currency) }} goal{{ $pct >= 100 ? ' — goal reached!' : '' }}
                                    </p>
                                </div>
                                <strong class="iu-font-size-20px iu-color-var-color-accent">{{ $pct }}%</strong>
                            </div>
                            <div class="iu-margin-top-12px iu-height-10px iu-border-radius-999px iu-background-rgba-255-255-255-12 iu-overflow-hidden" role="progressbar" aria-valuenow="{{ $pct }}" aria-valuemin="0" aria-valuemax="100" aria-label="Fundraising progress"
                                >
                                <div class="iu-height-100 iu-border-radius-inherit iu-background-linear-gradient-90deg-var-color-accent-8b5cf6" style="width: {{ $pct }}%"></div>
                            </div>
                            <p class="eb-help-text iu-margin-10px-0-0">Add a donation or pay-what-you-can item from the menu below to contribute.</p>
                        </div>
                    @endif
                    @if($menu->isEmpty())
                        <div class="card-navy iu-text-align-center iu-padding-36px-20px">
                            <h3 class="iu-font-size-16px iu-font-weight-700 iu-color-var-color-legacy-heading iu-margin-0-0-6px">No food menu</h3>
                            <p class="iu-font-size-13px iu-color-var-color-text-secondary iu-margin-0">This event has no food to order in advance.</p>
                        </div>
                    @else
                        <div class="card-navy iu-margin-bottom-16px iu-padding-16px-20px iu-display-flex iu-justify-content-space-between iu-align-items-center iu-gap-12px iu-flex-wrap-wrap">
                            <div>
                                <p class="iu-font-size-13px iu-color-var-color-text-primary iu-font-weight-600 iu-margin-0">
                                    @if($canOrder && $event->supports_food_ordering)
                                        Order food with your tickets or on its own, and collect it at the event with your order QR code.
                                    @else
                                        Food ordering is closed for this event. The menu is shown for reference.
                                    @endif
                                </p>
                                @if($event->food_service_start_time && $event->food_service_end_time)
                                    <p class="iu-font-size-12px iu-color-var-color-text-secondary iu-margin-4px-0-0">
                                        Service hours: <strong class="iu-color-var-color-legacy-heading">{{ $event->food_service_start_time }} – {{ $event->food_service_end_time }}</strong>
                                    </p>
                                @endif
                                @if(!empty($paymentMethods))
                                    <p class="iu-font-size-12px iu-color-var-color-text-secondary iu-margin-4px-0-0">
                                        Pay for food with: <strong class="iu-color-var-color-legacy-heading">{{ collect($paymentMethods)->pluck('label')->join(', ') }}</strong>
                                    </p>
                                @endif
                            </div>
                            @if($canOrder && $event->supports_food_ordering)
                                <a href="{{ auth()->check() ? route('checkout.food', $event) : route('guest.checkout.show', $event) }}" class="eb-btn eb-btn-primary eb-btn-sm">
                                    Order Food
                                </a>
                            @endif
                        </div>

                        <div class="menu-grid">
                            @foreach($menu as $item)
                                <x-food-card :item="$item" :currency="$currency" />
                            @endforeach
                        </div>
                    @endif
                </div>

                <!-- TAB 3: DETAILS: description, pickup, payment, fees, refunds and the event QR code -->
                <div class="tab-pane" id="pane-details" role="tabpanel" aria-labelledby="tab-details-btn" tabindex="0">
                    <div class="card-navy iu-display-flex iu-flex-direction-column iu-gap-20px">
                        <div>
                            <h2 class="eb-text-section-title iu-margin-0-0-8px">About this event</h2>
                            <p class="iu-font-size-13px iu-color-var-color-legacy-body iu-line-height-1-6 iu-margin-0 iu-white-space-pre-line">{{ $event->description ?: $event->tagline }}</p>
                        </div>

                        @if($event->pickup_instructions && $menu->isNotEmpty())
                            <div>
                                <h3 class="eb-text-section-title iu-margin-0-0-6px">Food pickup</h3>
                                <p class="iu-font-size-13px iu-color-var-color-legacy-body iu-margin-0">{{ $event->pickup_instructions }}</p>
                            </div>
                        @endif

                        <div id="payment-methods">
                            <h3 class="eb-text-section-title iu-margin-0-0-8px">Accepted payment methods</h3>
                            @if($paymentMethods === [])
                                <p class="iu-font-size-13px iu-color-var-color-legacy-muted iu-margin-0">The organizer has not set up a payment method yet, so orders can't be paid for at the moment.</p>
                            @else
                                <div class="eb-stack iu-gap-8px">
                                    @foreach($paymentMethods as $method)
                                        @php
                                            $pmVal = $method['value'] ?? '';
                                            $pmIcon = ['bank' => 'bank', 'zelle' => 'phone', 'cashapp' => 'phone', 'cash_app_pay' => 'phone', 'cash' => 'cash', 'card' => 'credit-card', 'paypal' => 'globe'][$pmVal] ?? ($method['icon'] ?? 'payment');
                                        @endphp
                                        <div class="eb-payment-card iu-display-flex iu-align-items-center iu-gap-12px iu-padding-10px-14px iu-border-radius-12px">
                                            <span class="eb-payment-icon" data-method="{{ $pmVal }}" aria-hidden="true">
                                                <x-icon :name="$pmIcon" size="md" />
                                            </span>
                                            <div class="iu-min-width-0 iu-flex-1">
                                                <strong class="iu-color-var-color-legacy-heading iu-font-size-13px iu-display-block">{{ $method['label'] }}</strong>
                                                <span class="iu-font-size-12px iu-color-var-color-legacy-body">{{ $method['description'] }}</span>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                                <p class="iu-font-size-12px iu-color-var-color-legacy-muted iu-margin-6px-0-0">Transfers and cash are marked paid only after the organizer confirms them.</p>
                            @endif
                        </div>

                        <div id="fees-and-taxes">
                            <h3 class="eb-text-section-title iu-margin-0-0-6px">Fees and taxes</h3>
                            @if($packagingFeeMinor <= 0 && $chargeRules === [])
                                <p class="iu-font-size-13px iu-color-var-color-legacy-body iu-margin-0">No fees or taxes are added. You pay the ticket and food prices shown.</p>
                            @else
                                <ul class="iu-margin-0 iu-padding-left-18px iu-font-size-13px iu-color-var-color-legacy-body iu-line-height-1-6">
                                    @if($packagingFeeMinor > 0)
                                        <li><strong class="iu-color-var-color-legacy-heading">Packaging fee</strong> (organizer fee): {{ \App\Support\Money::formatMinor($packagingFeeMinor, $currency) }} per order with food</li>
                                    @endif
                                    @foreach($chargeRules as $rule)
                                        <li><strong class="iu-color-var-color-legacy-heading">{{ $rule->label }}</strong> ({{ strtolower($rule->kindLabel()) }}): {{ $rule->describe() }}</li>
                                    @endforeach
                                </ul>
                                <p class="iu-font-size-12px iu-color-var-color-legacy-muted iu-margin-6px-0-0">The exact amount of each fee and tax is shown, line by line, before you confirm your order.</p>
                            @endif
                        </div>

                        <div id="refund-policy">
                            <h3 class="eb-text-section-title iu-margin-0-0-6px">Cancellations and refunds</h3>
                            @php $refundPolicyNotes = $event->refund_policy_notes ?: $policy?->refund_policy_notes; @endphp
                            @php $refundDeadlineHours = $event->refund_policy_deadline_hours ?? $policy?->refund_policy_deadline_hours; @endphp
                            @php $refundMode = $event->refund_policy_mode ?? $policy?->refund_policy_mode ?? 'manual_full_and_partial'; @endphp
                            @if(trim((string) $refundPolicyNotes) !== '')
                                <p class="iu-font-size-13px iu-color-var-color-legacy-body iu-margin-0 iu-white-space-pre-line">{{ $refundPolicyNotes }}</p>
                            @else
                                <p class="iu-font-size-13px iu-color-var-color-legacy-body iu-margin-0">The organizer has not published a refund policy. Contact them before you buy if you may need a refund.</p>
                            @endif
                            @if($refundDeadlineHours !== null)
                                <p class="iu-font-size-12px iu-color-var-color-legacy-muted iu-margin-6px-0-0">Refund requests close {{ (int) $refundDeadlineHours }} hours before the event starts.</p>
                            @endif
                            <p class="iu-font-size-12px iu-color-var-color-legacy-body iu-margin-6px-0-0">
                                @if($refundMode === 'non_refundable') This event is marked non-refundable.
                                @elseif($refundMode === 'manual_full_only') Organizers may record full manual refunds for supported payment methods; partial refunds are not offered.
                                @else Organizers may record full or partial manual refunds for supported payment methods.
                                @endif
                            </p>
                            <p class="iu-font-size-12px iu-color-var-color-legacy-muted iu-margin-6px-0-0">EventBite cannot process provider-backed refunds. A cancellation request or approval is not a completed refund; the organizer must complete any supported manual refund and record its reference.</p>
                            @php $nonRefundableCategories = $event->non_refundable_ticket_categories ?? []; @endphp
                            @if(count($nonRefundableCategories))
                                <p class="iu-font-size-12px iu-color-var-color-legacy-muted iu-margin-6px-0-0">Non-refundable ticket types: {{ implode(', ', $nonRefundableCategories) }}.</p>
                            @endif
                            <p class="iu-font-size-12px iu-color-var-color-legacy-muted iu-margin-6px-0-0">
                                @if(($event->host_cancellation_policy ?? $policy?->host_cancellation_policy) === 'manual_refund_if_supported') If the host cancels, a manual refund may be recorded only for a supported payment method.
                                @else If the host cancels, contact the organizer; no automatic refund is promised.
                                @endif
                            </p>
                            <p class="iu-font-size-12px iu-color-var-color-legacy-muted iu-margin-6px-0-0">
                                @if(($event->postponement_policy ?? $policy?->postponement_policy ?? 'tickets_valid_for_new_date') === 'tickets_valid_for_new_date') If postponed or rescheduled, existing tickets remain valid for the new date.
                                @else If postponed or rescheduled, contact the organizer for next steps.
                                @endif
                            </p>
                            <p class="iu-font-size-12px iu-color-var-color-legacy-muted iu-margin-6px-0-0">
                                @if(($event->weather_cancellation_policy ?? $policy?->weather_cancellation_policy ?? 'contact_organizer') === 'reschedule_tickets_valid') For weather cancellation, the event will be rescheduled and existing tickets remain valid.
                                @elseif(($event->weather_cancellation_policy ?? $policy?->weather_cancellation_policy ?? 'contact_organizer') === 'manual_refund_if_supported') For weather cancellation, a manual refund may be recorded only for a supported payment method.
                                @else For weather cancellation, contact the organizer; no automatic refund is promised.
                                @endif
                            </p>
                            @php $foodCancelHours = $event->food_order_cancellation_deadline_hours ?? $policy?->food_order_cancellation_deadline_hours; @endphp
                            @php $foodModifyHours = $event->food_order_modification_deadline_hours ?? $policy?->food_order_modification_deadline_hours; @endphp
                            @if($foodCancelHours !== null)
                                <p class="iu-font-size-12px iu-color-var-color-legacy-muted iu-margin-6px-0-0">Food cancellation requests close {{ (int) $foodCancelHours }} hours before the event starts.</p>
                            @endif
                            @if($foodModifyHours !== null)
                                <p class="iu-font-size-12px iu-color-var-color-legacy-muted iu-margin-6px-0-0">Food orders cannot be modified in EventBite; contact the organizer at least {{ (int) $foodModifyHours }} hours before the event.</p>
                            @endif
                            @if($foodCancelHours !== null && $refundDeadlineHours !== null)
                                <p class="iu-font-size-12px iu-color-var-color-legacy-muted iu-margin-6px-0-0">If multiple cancellation cutoffs apply, the earliest deadline controls.</p>
                            @endif
                        </div>

                        <div class="iu-border-top-1px-solid-rgba-255-255-255-0-08 iu-padding-top-16px" id="food-safety-and-alcohol-policy">
                            <h3 class="eb-text-section-title iu-margin-0-0-6px">Food safety, allergen &amp; alcohol compliance</h3>
                            <p class="iu-font-size-12px iu-color-var-color-legacy-body iu-line-height-1-6 iu-margin-0">
                                Event hosts and participating vendors are independently responsible for safe food preparation, proper cooking and holding temperatures, refrigeration, sanitation, allergen identification, and required state, county, and municipal food-service permits and inspections. Guests with severe allergies should confirm cross-contamination precautions directly with the organizer before ordering.
                            </p>
                            @if($event->serves_alcohol)
                                <p class="iu-font-size-12px iu-color-var-color-legacy-warning iu-line-height-1-6 iu-margin-8px-0-0 iu-font-weight-600">
                                    Alcohol Service &amp; Age Restriction Notice: Alcohol is served at this event subject to state and local liquor laws. Valid government-issued photo ID and minimum legal drinking age verification are strictly required at the venue.
                                </p>
                            @endif
                            <p class="iu-font-size-12px iu-color-var-color-legacy-muted iu-line-height-1-5 iu-margin-6px-0-0">
                                Purchasing an event ticket does not automatically authorize alcohol consumption, and EventBite does not grant an alcohol licence.
                            </p>
                            @auth
                                <details class="iu-margin-top-10px" id="report-safety-issue" @if($errors->hasAny(['category', 'description', 'occurred_on'])) open @endif>
                                    <summary class="iu-cursor-pointer iu-font-size-12px iu-font-weight-700 iu-color-var-color-legacy-warning">Report a safety issue at this event</summary>
                                    <form class="iu-display-grid iu-gap-8px iu-margin-top-8px" method="POST" action="{{ route('events.safety-report', $event->id) }}">
                                        @csrf
                                        <p class="iu-font-size-12px iu-color-var-color-legacy-body iu-margin-0">Your report goes to EventBite's compliance team, not the host. If someone is in danger, call 911.</p>
                                        <label class="iu-font-size-12px iu-color-var-color-text-secondary">What kind of issue
                                            <select name="category" required class="eb-input iu-margin-top-4px">
                                                @foreach(\App\Models\Compliance\ComplianceSafetyReport::CATEGORIES as $value => $label)
                                                    <option value="{{ $value }}" @selected(old('category') === $value)>{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                        <label class="iu-font-size-12px iu-color-var-color-text-secondary">What happened
                                            <textarea name="description" required minlength="20" maxlength="5000" rows="3" class="eb-input iu-margin-top-4px">{{ old('description') }}</textarea>
                                        </label>
                                        @error('description')<p class="iu-font-size-12px iu-color-var-color-legacy-danger iu-margin-0">{{ $message }}</p>@enderror
                                        <label class="iu-font-size-12px iu-color-var-color-text-secondary">When it happened (optional)
                                            <input type="date" name="occurred_on" value="{{ old('occurred_on') }}" max="{{ now()->toDateString() }}" class="eb-input iu-margin-top-4px">
                                        </label>
                                        <label class="iu-font-size-12px iu-color-var-color-text-secondary iu-display-flex iu-gap-6px"><input type="checkbox" name="may_contact" value="1"> EventBite may contact me about this report</label>
                                        <div><button type="submit" class="eb-btn eb-btn-secondary eb-btn-sm">Send report</button></div>
                                    </form>
                                </details>
                            @endauth
                        </div>

                        @if($eventQr)
                            <div id="event-qr" class="eb-promotional-qr-card" data-qr-type="promotional">
                                <div class="eb-promotional-qr-well">
                                    <img class="iu-background-var-color-qr-surface iu-border-1px-solid-var-color-border iu-border-radius-8px iu-padding-6px iu-display-block" src="{{ $eventQr['image'] }}" alt="QR code linking to this event page" width="120" height="120">
                                </div>
                                <div class="iu-min-width-0 iu-flex-1">
                                    <span class="eb-badge eb-badge-info iu-margin-bottom-6px">Promotional Share Code · Not an Admission Ticket</span>
                                    <h3 class="iu-font-size-15px iu-font-weight-800 iu-color-var-color-legacy-heading iu-margin-0-0-4px">Share this event</h3>
                                    <p class="iu-font-size-12px iu-color-var-color-legacy-muted iu-margin-0-0-4px">Scan to open this page. This code is for sharing only and is not a ticket.</p>
                                    <a class="iu-font-size-12px iu-color-var-color-accent iu-word-break-break-all" href="{{ $eventQr['link'] }}">{{ $eventQr['link'] }}</a>
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
            </div>

            <!-- Schedule and line-up, as the host published them -->
            @php $publicSchedule = app(\App\Services\Events\ScheduleService::class)->publicSchedule($event); @endphp
            @if($publicSchedule->isNotEmpty())
                <div class="card-navy">
                    @include('events.partials.schedule', ['schedule' => $publicSchedule, 'performers' => $event->performers()->with('activities')->get(), 'headingLevel' => 3])
                </div>
            @endif

            <!-- Live Event Feed: host-published updates -->
            @include('event-feed._posts', ['event' => $event])

            <!-- Sponsors and vendors, as the host credited and approved them -->
            @php
                $partnersService = app(\App\Services\Events\PartnersService::class);
                $pageSponsors = $partnersService->sponsorsFor($event, 'page');
                $pageVendors = $partnersService->publicVendors($event);
                $vendorState = $partnersService->applicationsState($event);
            @endphp
            @if($pageSponsors->isNotEmpty() || $pageVendors->isNotEmpty() || $vendorState['open'])
                <div class="card-navy eb-stack iu-gap-var-space-4">
                    @include('events.partials.partners', ['sponsors' => $pageSponsors, 'vendors' => $pageVendors, 'vendorState' => $vendorState])
                </div>
            @endif

            <!-- 4. Photos: this event's own gallery, flyer and dish photos, never a fixed set -->
            @php
                // The host's gallery first (approved photos, in their order), then the flyer, then dishes with photos.
                // Each photo says what it is: the event's own, or a sample image labelled as illustrative.
                $photos = $event->visibleGallery()->toBase()->map(fn ($media) => ['image' => $media->responsiveImage(), 'caption' => $media->alt_text, 'kind' => 'event', 'report' => ['kind' => 'gallery', 'target' => $media->id]])
                    ->when($event->hasFlyer(), fn ($c) => $c->push(['image' => $event->coverImage(), 'caption' => $event->flyer_alt_text ?: $event->title . ' flyer', 'kind' => 'flyer', 'report' => ['kind' => 'flyer', 'target' => null]]))
                    ->merge($event->performers->filter(fn ($performer) => \App\Services\MediaStorageService::isStoredPath($performer->photo_path))->map(fn ($performer) => ['image' => \App\Support\ResponsiveImage::forPerformer($performer), 'caption' => $performer->photo_alt_text ?: 'Photo of ' . $performer->name, 'kind' => 'performer', 'report' => null]))
                    ->merge($event->menuItems->where('is_active', true)->map(fn ($item) => ['item' => $item, 'image' => $item->responsiveImage()])
                        ->filter(fn ($row) => $row['image'] !== null && (!$row['image']->illustrative || \App\Support\ImageSubjects::sampleFitsMenuItem($row['item']->display_image_url, $row['item'])))
                        ->map(fn ($row) => ['image' => $row['image'], 'caption' => $row['item']->name, 'kind' => $row['image']->illustrative ? 'illustrative' : 'dish',
                            'report' => $row['image']->illustrative ? null : ['kind' => 'menu', 'target' => $row['item']->id]]))
                    ->unique(fn ($photo) => $photo['image']->src)->take(9)->values();
            @endphp
            @if($photos->isNotEmpty())
            @include('events.partials.photos')
            @endif

            <!-- 5. Host / Organizer Information -->
            @include('events.partials.host-info')

            <!-- 6. Cancellation & Refund Information Overview -->
            @php
                $overviewRefundNotes = $event->refund_policy_notes ?: $policy?->refund_policy_notes;
                $overviewRefundHours = $event->refund_policy_deadline_hours ?? $policy?->refund_policy_deadline_hours;
                $overviewRefundMode = $event->refund_policy_mode ?? $policy?->refund_policy_mode ?? 'manual_full_and_partial';
            @endphp
            <div class="card-navy" id="cancellation-refund-overview">
                <div class="iu-display-flex iu-justify-content-space-between iu-align-items-flex-start iu-gap-12px iu-flex-wrap-wrap iu-margin-bottom-10px">
                    <div>
                        <div class="iu-font-size-10px iu-text-transform-uppercase iu-letter-spacing-0-05em iu-color-var-color-text-muted iu-font-weight-700">Policy Summary</div>
                        <h3 class="iu-font-size-16px iu-font-weight-800 iu-color-var-color-legacy-heading iu-margin-2px-0-0">Cancellation &amp; Refund Information</h3>
                    </div>
                    <button type="button" data-csp-click="switchToRefunds" class="btn-glass iu-font-size-11px iu-padding-5px-12px">
                        Full policy details
                    </button>
                </div>
                <p class="iu-font-size-13px iu-color-var-color-text-secondary iu-line-height-1-55 iu-margin-0">
                    @if(trim((string) $overviewRefundNotes) !== '')
                        {{ $overviewRefundNotes }}
                    @else
                        The organizer has not published a refund policy. Contact them before you buy if you may need a refund.
                    @endif
                </p>
                <div class="iu-display-flex iu-flex-wrap-wrap iu-gap-8px iu-margin-top-12px">
                    @if($overviewRefundHours !== null)
                        <span class="eb-badge eb-badge-info">Cutoff: {{ (int) $overviewRefundHours }}h before start</span>
                    @endif
                    <span class="eb-badge {{ $overviewRefundMode === 'non_refundable' ? 'eb-badge-error' : 'eb-badge-info' }}">
                        @if($overviewRefundMode === 'non_refundable') Non-refundable
                        @elseif($overviewRefundMode === 'manual_full_only') Full manual refunds only
                        @else Full or partial manual refunds
                        @endif
                    </span>
                </div>
            </div>
        </div>

        <!-- RIGHT COLUMN: Sticky Ticket Reservation Panel -->
        <div class="iu-position-sticky iu-top-24px iu-display-flex iu-flex-direction-column iu-gap-16px">
            <div class="card-navy iu-box-shadow-var-shadow-elevated iu-border-color-var-color-border-strong iu-border-top-color-rgba-255-255-255-0-16">
                <div class="iu-margin-bottom-14px">
                    @if($fromPriceText)
                        <div class="iu-font-size-28px iu-font-weight-900 iu-color-var-color-legacy-heading iu-font-variant-numeric-tabular-nums iu-letter-spacing-0-02em">{{ $fromPriceText }}</div>
                        <div class="iu-font-size-11px iu-color-var-color-text-secondary iu-font-weight-700">Ticket prices; fees and taxes are shown before you pay</div>
                    @endif
                    @php $tone = ['success' => 'eb-badge-success', 'danger' => 'eb-badge-error', 'warning' => 'eb-badge-warning'][$availability['tone']] ?? 'eb-badge-info'; @endphp
                    <span class="eb-badge {{ $tone }} iu-margin-top-8px">
                        <span class="eb-badge-dot" aria-hidden="true"></span>
                        <span>{{ $availability['label'] }}</span>
                    </span>
                </div>

                @if(!empty($tiers))
                    <div class="detail-well iu-margin-bottom-14px iu-padding-12px iu-display-flex iu-flex-direction-column iu-gap-8px">
                        @foreach(array_slice($tiers, 0, 3) as $summaryTier)
                            <div class="iu-display-flex iu-justify-content-space-between iu-align-items-center iu-gap-8px iu-font-size-12px">
                                <span class="eb-clamp-2 iu-color-var-color-text-primary iu-font-weight-600">{{ $summaryTier['name'] }}</span>
                                <span class="iu-color-var-color-accent iu-font-weight-800 iu-font-variant-numeric-tabular-nums iu-flex-shrink-0">{{ \App\Support\Money::formatMinor($summaryTier['price_minor'], $summaryTier['currency']) }}</span>
                            </div>
                        @endforeach
                    </div>
                @endif

                @if($canOrder)
                    @auth
                        <a href="{{ route('checkout.tickets', $event) }}" class="btn-gradient-purchase" id="btn-blade-purchase-tickets"
                           data-track="checkout_step" data-step="start">
                            <span>{{ collect($tiers)->contains('on_sale', true) ? 'Get tickets' : 'Order food' }}</span>
                            <x-icon name="arrow-right" size="sm" />
                        </a>
                    @else
                        <a href="{{ route('guest.checkout.show', $event) }}" class="btn-gradient-purchase" id="btn-blade-signin-purchase"
                           data-track="checkout_step" data-step="start">
                            <span>Check out as a guest</span>
                            <x-icon name="arrow-right" size="sm" />
                        </a>
                        <p class="iu-font-size-12px iu-color-var-color-text-secondary iu-text-align-center iu-margin-8px-0-0">
                            No account needed · <a class="iu-color-var-color-accent iu-font-weight-700" href="{{ route('login') }}">Sign in</a> for the full checkout
                        </p>
                    @endauth
                @elseif($purchasesClosed)
                    <p class="iu-font-size-13px iu-color-var-color-legacy-body iu-margin-0">{{ \App\Services\Events\EventPurchaseEligibility::messageFor($event) }}</p>
                @else
                    <p class="iu-font-size-13px iu-color-var-color-legacy-body iu-margin-0">{{ $availability['label'] }}. Tickets can't be bought right now.</p>
                @endif

                @auth
                    @php $isSaved = \App\Models\SavedEvent::where('user_id', auth()->id())->where('event_id', $event->id)->exists(); @endphp
                    <form class="iu-margin-top-10px" method="POST" action="{{ route('events.save.toggle', $event->id) }}">
                        @csrf
                        <button type="submit" class="btn-glass iu-width-100 iu-justify-content-center iu-padding-11px-16px iu-border-radius-12px iu-font-size-13px">
                            <x-icon name="heart" size="sm" />
                            <span>{{ $isSaved ? 'Saved — tap to remove' : 'Save event' }}</span>
                        </button>
                    </form>
                @endauth

                <!-- Jump to Food Ordering -->
                @if($menu->isNotEmpty())
                    <button type="button" data-csp-click="switchSection" data-csp-args='["food"]' class="btn-glass iu-width-100 iu-justify-content-center iu-margin-top-10px iu-padding-11px-16px iu-border-radius-12px iu-font-size-13px">
                        <x-icon name="utensils" size="sm" />
                        <span>View the menu ({{ $menu->count() }})</span>
                    </button>
                @endif

                <div class="iu-margin-top-14px iu-font-size-11px iu-color-var-color-text-secondary iu-text-align-center iu-line-height-1-4">
                    Your ticket QR code appears in My tickets once your payment is confirmed. <a class="iu-color-var-color-accent iu-font-weight-700" href="#payment-methods" data-csp-click="switchSection" data-csp-args='["details"]'>Payment, fees and refunds</a>
                </div>
            </div>
        </div>
    </div>

    {{-- FAQs: host-defined questions and answers --}}
    @php $eventFaqs = collect(is_array($event->faqs ?? null) ? $event->faqs : [])->filter(fn ($f) => is_array($f) && filled($f['question'] ?? null))->values(); @endphp
    @if($eventFaqs->isNotEmpty())
        <section class="eb-card eb-checkout-body iu-margin-top-var-space-5" aria-labelledby="event-faqs-heading">
            <h2 id="event-faqs-heading" class="eb-text-section-title iu-margin-0-0-var-space-3">Frequently asked questions</h2>
            <div class="eb-stack iu-gap-var-space-2">
                @foreach($eventFaqs as $faq)
                    <details>
                        <summary class="iu-cursor-pointer iu-font-weight-600">{{ $faq['question'] }}</summary>
                        <p class="eb-text-supporting iu-margin-var-space-2-0-0 iu-white-space-pre-line">{{ $faq['answer'] }}</p>
                    </details>
                @endforeach
            </div>
        </section>
    @endif

    {{-- Reviews: aggregate + latest visible reviews + post-purchase review form --}}
    @include('events.partials.reviews')

    {{-- Related events: same category or city first (ordered in the controller), soonest upcoming. --}}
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

    {{-- Phones: the price and the way to buy stay in reach above the bottom navigation, wherever the reader is --}}
    @if($canOrder)
        <div class="eb-buy-bar" role="region" aria-label="Buy tickets">
            <div class="iu-min-width-0">
                @if($fromPriceText)<strong class="iu-display-block iu-font-size-1rem iu-color-var-color-text-primary">{{ $fromPriceText }}</strong>@endif
                <span class="iu-font-size-0-75rem iu-color-var-color-text-secondary">{{ $availability['label'] }}</span>
            </div>
            @auth
                <a href="{{ route('checkout.tickets', $event) }}" class="eb-btn eb-btn-primary" data-track="checkout_step" data-step="start">{{ collect($tiers)->contains('on_sale', true) ? 'Get tickets' : 'Order food' }}</a>
            @else
                <a href="{{ route('guest.checkout.show', $event) }}" class="eb-btn eb-btn-primary" data-track="checkout_step" data-step="start">Buy as guest</a>
            @endauth
        </div>
    @endif
</div>

    {{-- Sticky purchase-bar styles live in public/css/07-page-specific.css. --}}

<script nonce="{{ $cspNonce ?? '' }}">
    // Tab switching logic: swaps the active section content and keeps ARIA tab
    // state (aria-selected, tabindex, hidden) in sync for assistive technology.
    function switchSection(tabName, moveFocus) {
        document.querySelectorAll('.section-tab-btn').forEach(btn => {
            btn.classList.remove('active');
            btn.setAttribute('aria-selected', 'false');
            btn.setAttribute('tabindex', '-1');
        });
        document.querySelectorAll('.tab-pane').forEach(pane => {
            pane.classList.remove('active');
            pane.hidden = true;
        });

        const targetBtn = document.getElementById('tab-' + tabName + '-btn');
        const targetPane = document.getElementById('pane-' + tabName);

        if (targetBtn) {
            targetBtn.classList.add('active');
            targetBtn.setAttribute('aria-selected', 'true');
            targetBtn.setAttribute('tabindex', '0');
        }
        if (targetPane) {
            targetPane.classList.add('active');
            targetPane.hidden = false;
            if (moveFocus) { targetPane.focus(); }
        }
    }

    function switchToRefunds() {
        switchSection('details');
        const el = document.getElementById('refund-policy');
        if (el && el.scrollIntoView) { el.scrollIntoView({ behavior: 'smooth' }); }
    }

    // WAI-ARIA tabs keyboard pattern: Arrow keys / Home / End move between tabs.
    (function () {
        const tablist = document.getElementById('event-section-tabs');
        if (!tablist) { return; }
        tablist.addEventListener('keydown', function (event) {
            const tabs = Array.from(tablist.querySelectorAll('[role="tab"]'));
            const index = tabs.indexOf(document.activeElement);
            if (index === -1) { return; }
            let next = null;
            if (event.key === 'ArrowRight') { next = tabs[(index + 1) % tabs.length]; }
            else if (event.key === 'ArrowLeft') { next = tabs[(index - 1 + tabs.length) % tabs.length]; }
            else if (event.key === 'Home') { next = tabs[0]; }
            else if (event.key === 'End') { next = tabs[tabs.length - 1]; }
            if (!next) { return; }
            event.preventDefault();
            const name = next.id.replace('tab-', '').replace('-btn', '');
            switchSection(name, true);
            next.focus();
        });
    })();


    // Share Event
    function copyEventLink() {
        navigator.clipboard.writeText(window.location.href).then(function () {
            showDetailToast('Event link copied to clipboard!');
        }).catch(function () {
            showDetailToast('Copy failed — long-press the address bar to copy the link.');
        });
    }

    function shareCurrentEvent() {
        if (navigator.share) {
            navigator.share({
                title: document.title,
                url: window.location.href
            }).catch(() => {});
        } else {
            navigator.clipboard.writeText(window.location.href);
            showDetailToast('Event link copied to clipboard! 📋');
        }
    }

    function showDetailToast(msg) {
        const toast = document.getElementById('detail-toast');
        if (toast) {
            toast.innerText = msg;
            toast.style.display = 'block';
            setTimeout(() => { toast.style.display = 'none'; }, 3000);
        }
    }

    // Photo viewer for the gallery strip (see #photo-lightbox).
    (function () {
        const dialog = document.getElementById('photo-lightbox');
        if (!dialog || typeof dialog.showModal !== 'function') return;
        const image = document.getElementById('photo-lightbox-image');
        const caption = document.getElementById('photo-lightbox-caption');
        let index = 0, opener = null;
        const items = () => Array.from(document.querySelectorAll('[data-lightbox-src]'));
        function show(i) {
            const list = items();
            if (!list.length) return;
            index = (i + list.length) % list.length;
            const item = list[index];
            image.src = item.dataset.lightboxSrc;
            image.alt = item.dataset.lightboxCaption;
            caption.textContent = item.dataset.lightboxCaption + ' (' + (index + 1) + ' of ' + list.length + ')';
            dialog.querySelectorAll('[data-lightbox-step]').forEach(b => { b.hidden = list.length < 2; });
        }
        document.addEventListener('click', function (event) {
            const trigger = event.target.closest('[data-lightbox-src]');
            if (!trigger) return;
            opener = trigger;
            show(items().indexOf(trigger));
            dialog.showModal();
            dialog.querySelector('[data-lightbox-close]').focus();
        });
        dialog.addEventListener('click', function (event) {
            const step = event.target.closest('[data-lightbox-step]');
            if (step) { show(index + Number(step.dataset.lightboxStep)); return; }
            if (event.target.closest('[data-lightbox-close]') || event.target === dialog) dialog.close();
        });
        dialog.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowRight') { show(index + 1); event.preventDefault(); }
            if (event.key === 'ArrowLeft') { show(index - 1); event.preventDefault(); }
        });
        dialog.addEventListener('close', function () { image.src = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'; if (opener) opener.focus(); });
    })();
</script>
@endsection
