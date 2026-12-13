@extends('layouts.app')

@section('title', 'EventBite — Events, Food & Culture Across the U.S.')
@section('page-title', 'Discover events')

@section('meta-description')
    {{ \App\Services\Seo\MetaDescriptionService::forHomepage() }}
@endsection

@push('canonical')
    <x-canonical :url="config('app.url')" />
@endpush

@push('head')
<script type="application/ld+json">
        {!! \App\Services\Seo\SchemaService::organization() !!}
    </script>
    <script type="application/ld+json">
        {!! \App\Services\Seo\SchemaService::website() !!}
    </script>
@endpush

@section('content')
@php
    $marketValue = fn ($m) => strtoupper($m->state_code) . ':' . strtolower($m->city);
    $sections = [
        ['id' => 'featured', 'title' => 'Featured events', 'note' => 'Coming up soonest in our featured cities.', 'events' => $featured, 'more' => route('events.index')],
        ['id' => 'food-festivals', 'title' => 'Upcoming food festivals', 'note' => 'A range of cuisines, one event per tradition first.', 'events' => $foodFestivals, 'more' => route('events.index', ['category' => 'food'])],
        ['id' => 'music', 'title' => 'Live music & nightlife', 'note' => 'Concerts, DJs and dances across genres.', 'events' => $music, 'more' => route('events.index', ['category' => 'music'])],
        ['id' => 'culture', 'title' => 'Cultural & community celebrations', 'note' => null, 'events' => $culture, 'more' => route('events.index', ['category' => 'culture'])],
        ['id' => 'family', 'title' => 'Family-friendly', 'note' => 'Family categories or family and child tickets.', 'events' => $family, 'more' => route('events.index', ['q' => 'family'])],
        ['id' => 'food-traditions', 'title' => 'Food from many traditions', 'note' => 'Cookouts and food days from different culinary traditions.', 'events' => $foodTraditions, 'more' => route('events.index', ['category' => 'food'])],
        ['id' => 'seasonal', 'title' => 'Seasonal & cultural celebrations', 'note' => 'Celebrations in the next few months.', 'events' => $seasonal, 'more' => null],
        ['id' => 'past', 'title' => 'Recently happened', 'note' => 'Look back at past events and the hosts behind them.', 'events' => $recentPast ?? collect(), 'more' => route('events.index', ['when' => 'past'])],
    ];
@endphp
<div class="eb-home">
    @php
        // Photography leads the hero: events with the host's own flyer first, then events shown by an illustrative
        // photo of their kind (labelled), then events with only their generated cover; soonest first within each.
        $heroArt = $featured->sortByDesc(fn ($event) => $event->hasFlyer() ? 2 : ($event->coverImage()->illustrative ? 1 : 0))->take(3)->values();
        // Event collections by kind of event, each with a photograph from the library when one is approved.
        $library = app(\App\Services\PhotoLibrary::class);
        $collections = [];
        $groupSubjects = [];
        foreach ((array) config('photo_library.groups') as $groupKey => $groupLabel) {
            $groupSubjects[$groupKey] = array_keys(array_filter(\App\Services\PhotoLibrary::subjects(), fn ($s) => $s['group'] === $groupKey));
        }
        // One grouped count for every collection instead of a COUNT per group.
        $subjectCounts = \App\Models\Event::allTenants()->where('status', 'published')->where('visibility', 'public')
            ->whereIn('photo_subject', array_merge(...array_values($groupSubjects) ?: [[]]))
            ->where(fn ($q) => $q->whereNull('event_date_iso')->orWhereDate('event_date_iso', '>=', now()->toDateString()))
            ->groupBy('photo_subject')->selectRaw('photo_subject, COUNT(*) as c')->pluck('c', 'photo_subject');
        foreach ($groupSubjects as $groupKey => $subjectKeys) {
            $groupLabel = config("photo_library.groups.{$groupKey}");
            $count = array_sum(array_map(fn ($key) => (int) ($subjectCounts[$key] ?? 0), $subjectKeys));
            $photo = collect($subjectKeys)->map(fn ($key) => $library->forSubject($key)->first())->filter()->first();
            if ($count > 0) {
                $collections[] = ['key' => $groupKey, 'label' => $groupLabel, 'count' => $count,
                    'image' => $photo ? \App\Support\ResponsiveImage::forLibraryPhoto($photo) : null];
            }
        }
        // A real photograph for each tradition: the flyer of an upcoming event that celebrates it.
        $traditionPhotos = [];
        foreach (collect($sections)->pluck('events')->map(fn ($events) => collect($events))->flatten(1)->unique('id') as $listed) {
            if (!$listed->hasFlyer() || !method_exists($listed, 'traditionLabels')) {
                continue;
            }
            foreach ($listed->traditionLabels() as $label) {
                $traditionPhotos[$label] ??= $listed;
            }
        }
        $upcomingCount = $markets->sum('upcoming_count') ?: $featured->count();
        // Sold/held ticket counts for every card on the page in two grouped queries (per-request,
        // never cached — held counts are viewer-specific).
        $stockEvents = collect([$trending ?? collect(), $pickedForYou ?? collect(), $near ?? collect()])
            ->merge(collect($sections)->pluck('events'))->flatten(1)->filter()->unique('id');
        $stock = \App\Services\Checkout\ListingStock::forEvents($stockEvents, auth()->id());
        $savedIds = auth()->check()
            ? \App\Models\SavedEvent::where('user_id', auth()->id())->whereIn('event_id', $stockEvents->pluck('id'))->pluck('event_id')
            : collect();
    @endphp
    @if($heroArt->isNotEmpty())
        @push('head')
            <x-preload-image :image="$heroArt->first()->coverImage()" sizes="(min-width: 1280px) 520px, 90vw" />
        @endpush
    @endif
    <section class="eb-home-hero eb-hero-cinematic" aria-labelledby="home-heading">
        <div class="eb-hero-backdrop" aria-hidden="true">
            <img class="iu-position-absolute iu-inset-0 iu-width-100 iu-height-100 iu-object-fit-cover iu-opacity-16" src="{{ asset('images/branding/backgrounds/eventbite-hero-1920.webp') }}" alt="" width="1920" height="1080" loading="eager" fetchpriority="high"
                >
            <span class="eb-hero-orb eb-hero-orb-lime"></span>
            <span class="eb-hero-orb eb-hero-orb-purple"></span>
            <span class="eb-hero-shape eb-hero-shape-ring"></span>
            <span class="eb-hero-shape eb-hero-shape-pill"></span>
        </div>
        <div class="eb-hero-grid">
        <div class="eb-hero-copy">
        <x-brand-logo class="iu-margin-bottom-var-space-3-0-75rem" variant="primary" alt="EventBite" />
        <p class="eb-hero-kicker"><x-icon name="sparkles" size="sm" /> Food · Music · Culture</p>
        <h1 id="home-heading" class="eb-text-display eb-hero-title">Events, food and culture across the U.S.</h1>
        <p class="eb-text-supporting eb-home-lede">
            Find food festivals, cookouts, live music and community celebrations from many traditions. Buy tickets and order food for pickup in one place.
        </p>

        <form method="GET" action="{{ route('events.index') }}" class="eb-home-search" role="search" aria-label="Search events">
            <div class="eb-form-group eb-m-0">
                <label for="home-q" class="eb-label">Search events, cities and towns</label>
                <input id="home-q" name="q" type="search" class="eb-input" placeholder="e.g. tamales, jollof, Atlanta, family day" autocomplete="off">
            </div>
            <div class="eb-form-group eb-m-0">
                <label for="home-city" class="eb-label">Location</label>
                <select id="home-city" name="city" class="eb-input">
                    <option value="">United States (all)</option>
                    @foreach($allMarkets as $m)
                        <option value="{{ $marketValue($m) }}" @selected($market && $market->id === $m->id)>{{ $m->city }}, {{ $m->state_code }}</option>
                    @endforeach
                </select>
            </div>
            <div class="eb-form-group eb-m-0">
                <label for="home-kind" class="eb-label">Category</label>
                <select id="home-kind" name="bucket" class="eb-input">
                    <option value="">All categories</option>
                    <option value="music">Music &amp; nightlife</option>
                    <option value="food">Food &amp; drink</option>
                    <option value="sports">Sports &amp; fitness</option>
                    <option value="culture">Culture &amp; community</option>
                </select>
            </div>
            <div class="eb-form-group eb-m-0">
                <label for="home-when" class="eb-label">When</label>
                <select id="home-when" name="date" class="eb-input">
                    <option value="">Any time</option>
                    <option value="weekend">This weekend</option>
                </select>
            </div>
            <button type="submit" class="eb-btn eb-btn-primary">Search</button>
        </form>

        <form method="GET" action="{{ route('home') }}" class="eb-home-near" id="home-near-form">
            <div class="eb-form-group eb-m-0">
                <label for="home-market" class="eb-label">Show events near</label>
                <select id="home-market" name="market" class="eb-input" data-csp-change="form.submit">
                    <option value="">Anywhere in the United States</option>
                    @foreach($allMarkets as $m)
                        <option value="{{ $m->id }}" @selected($market && $market->id === $m->id)>{{ $m->city }}, {{ $m->state_code }}</option>
                    @endforeach
                </select>
            </div>
            <noscript><button type="submit" class="eb-btn eb-btn-secondary">Show</button></noscript>
        </form>
        <dl class="eb-hero-stats">
            <div><dt>Upcoming events</dt><dd>{{ $upcomingCount }}</dd></div>
            <div><dt>Cities</dt><dd>{{ $allMarkets->count() }}</dd></div>
            <div><dt>Traditions</dt><dd>{{ count($traditions) }}</dd></div>
        </dl>
        </div>
        @if($heroArt->isNotEmpty())
            {{-- The featured events' own artwork: their uploaded flyer, or their generated cover. --}}
            <div class="eb-hero-art">
                @foreach($heroArt as $i => $art)
                    <a href="{{ route('events.show', $art->id) }}" class="eb-hero-card eb-hero-card-{{ $i }}" @if($i > 0) tabindex="-1" aria-hidden="true" @endif>
                        @php $heroCover = $art->coverImage(); @endphp
                        <x-responsive-image :image="$heroCover" :alt="$i === 0 ? 'Featured: ' . $art->title . ($heroCover->label ? ' (illustrative photo)' : '') : ''" :eager="$i === 0" sizes="(min-width: 1280px) 520px, 90vw" />
                        @if($i === 0)<x-image-label :image="$heroCover" corner="top-right" />@endif
                        @if($i === 0)
                            <span class="eb-hero-card-label"><span class="eb-badge eb-badge-accent">Featured</span></span>
                        @endif
                    </a>
                @endforeach
            </div>
        @endif
        </div>
    </section>

    @if($trending->isNotEmpty())
        <section aria-labelledby="trending-heading">
            <div class="eb-home-section-head">
                <div class="eb-section-titled">
                    <img src="{{ \App\Support\VisualAssets::heroFor('festival')['url'] }}" alt="" class="eb-section-art" width="56" height="56" loading="lazy">
                    <div>
                        <h2 id="trending-heading" class="eb-text-section-title eb-m-0">Trending now</h2>
                        <p class="eb-text-supporting iu-margin-2px-0-0">The events people are actually buying tickets for.</p>
                    </div>
                </div>
                <a class="eb-text-label" href="{{ route('events.index') }}">See all events →</a>
            </div>
            <div class="eb-grid-4 eb-home-rail">
                @foreach($trending as $event)
                    <x-event-card :event="$event" :stock="$stock[$event->id] ?? null" :saved="$savedIds->contains($event->id)" />
                @endforeach
            </div>
        </section>
    @endif

    @if($pickedForYou->isNotEmpty())
        <section aria-labelledby="picked-heading">
            <div class="eb-home-section-head">
                <div class="eb-section-titled">
                    <img src="{{ \App\Support\VisualAssets::heroFor('music')['url'] }}" alt="" class="eb-section-art" width="56" height="56" loading="lazy">
                    <div>
                        <h2 id="picked-heading" class="eb-text-section-title eb-m-0">Picked for you</h2>
                        <p class="eb-text-supporting iu-margin-2px-0-0">Based on the events you viewed recently.</p>
                    </div>
                </div>
            </div>
            <div class="eb-grid-4 eb-home-rail">
                @foreach($pickedForYou as $event)
                    <x-event-card :event="$event" :stock="$stock[$event->id] ?? null" :saved="$savedIds->contains($event->id)" />
                @endforeach
            </div>
        </section>
    @endif

    {{-- What EventBite does, in the order people do it --}}
    <section aria-labelledby="how-heading">
        <h2 id="how-heading" class="sr-only">How EventBite works</h2>
        <ol class="eb-home-steps">
            <li><span class="eb-step-icon"><x-icon name="globe" /></span><strong>Discover</strong><span class="eb-text-supporting">Events from many cultures and communities.</span></li>
            <li><span class="eb-step-icon"><x-icon name="map-pin" /></span><strong>Find events near you</strong><span class="eb-text-supporting">Search by city, town or tradition.</span></li>
            <li><span class="eb-step-icon"><x-icon name="ticket" /></span><strong>Buy tickets</strong><span class="eb-text-supporting">Prices, fees and taxes shown before you pay.</span></li>
            <li><span class="eb-step-icon"><x-icon name="utensils" /></span><strong>Order food</strong><span class="eb-text-supporting">Pre-order from the event's menu for pickup.</span></li>
            <li><span class="eb-step-icon"><x-icon name="cash" /></span><strong>Pay your way</strong><span class="eb-text-supporting">Bank transfer, Zelle, Cash App or cash, wherever the host accepts it.</span></li>
            <li><span class="eb-step-icon"><x-icon name="qr-frame" /></span><strong>Get your ticket</strong><span class="eb-text-supporting">Your QR ticket appears once the payment is confirmed, and is checked at the door.</span></li>
        </ol>
    </section>

    @if($traditions !== [])
        <section aria-labelledby="traditions-heading">
            <div class="eb-home-section-head">
                <div>
                    <h2 id="traditions-heading" class="eb-text-section-title eb-m-0">Explore cuisines &amp; traditions</h2>
                    <p class="eb-text-supporting iu-margin-2px-0-0">Food, music and celebrations from traditions across the diaspora — every cuisine welcome, none the default.</p>
                </div>
            </div>
            <ul class="eb-tradition-cards">
                @foreach($traditions as $label => $count)
                    @php $photoEvent = $traditionPhotos[$label] ?? null; $cuisineArt = $photoEvent ? null : \App\Support\VisualAssets::cuisineForTradition($label); @endphp
                    <li>
                        <a href="{{ route('events.index', ['q' => $label]) }}" class="eb-tradition-card{{ ($cuisineArt || $photoEvent) ? ' has-art' : '' }}" style="--tint: {{ ['var(--color-accent)', 'var(--color-purple-text)', 'var(--color-info-text)', 'var(--color-warning-text)', 'var(--color-success-text)', 'var(--color-legacy-danger)', 'var(--color-purple-text)'][crc32($label) % 7] }}; --turn: {{ crc32($label) % 360 }}deg;">
                            {{-- Illustrated cuisine artwork where one fits the tradition; decorative, the name says what it is. --}}
                            <span class="eb-tradition-art" aria-hidden="true">@if($photoEvent)<x-responsive-image :image="$photoEvent->coverImage()" alt="" sizes="240px" />@elseif($cuisineArt)<img src="{{ $cuisineArt['url'] }}" alt="" width="800" height="600" loading="lazy" decoding="async">@endif</span>
                            <span class="eb-tradition-name">{{ $label }}</span>
                            <span class="eb-tradition-count">{{ $count }} {{ \Illuminate\Support\Str::plural('event', $count) }}</span>
                            @if($photoEvent)<span class="eb-tradition-credit">Photo: {{ $photoEvent->title }}</span>@endif
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if($collections !== [])
        <section aria-labelledby="collections-heading">
            <div class="eb-home-section-head">
                <h2 id="collections-heading" class="eb-text-section-title eb-m-0">Browse by kind of event</h2>
            </div>
            <ul class="eb-tradition-cards">
                @foreach($collections as $collection)
                    <li>
                        <a href="{{ route('events.index', ['kind' => $collection['key']]) }}" class="eb-tradition-card{{ $collection['image'] ? ' has-art' : '' }} iu-position-relative" style="--tint: {{ ['var(--color-accent)', 'var(--color-purple-text)', 'var(--color-info-text)', 'var(--color-warning-text)'][crc32($collection['key']) % 4] }}; --turn: {{ crc32($collection['key']) % 360 }}deg">
                            {{-- An illustrative library photo of this kind of event, labelled; the name says what the collection is. --}}
                            <span class="eb-tradition-art" aria-hidden="true">@if($collection['image'])<x-responsive-image :image="$collection['image']" alt="" sizes="240px" />@endif</span>
                            <span class="eb-tradition-name">{{ $collection['label'] }}</span>
                            <span class="eb-tradition-count">{{ $collection['count'] }} {{ \Illuminate\Support\Str::plural('event', $collection['count']) }}</span>
                            @if($collection['image'])<span class="eb-tradition-credit">Illustrative photo</span>@endif
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if($market)
        <section aria-labelledby="near-heading">
            <div class="eb-home-section-head">
                <h2 id="near-heading" class="eb-text-section-title eb-m-0">Near {{ $market->city }}, {{ $market->state_code }}</h2>
                <a class="eb-text-label" href="{{ route('events.index', ['city' => $marketValue($market)]) }}">See all in {{ $market->city }} →</a>
            </div>
            @if($near->isEmpty())
                <x-empty-state illustration="events" title="No upcoming events in {{ $market->state_code }} yet" description="Try another city, or browse every event." />
            @else
                <div class="eb-grid-4 eb-home-rail">
                    @foreach($near as $event)
                        <x-event-card :event="$event" :stock="$stock[$event->id] ?? null" :saved="$savedIds->contains($event->id)" />
                    @endforeach
                </div>
            @endif
        </section>
    @endif

    @foreach($sections as $section)
        @continue($section['events']->isEmpty())
        @php $sectionArt = \App\Support\VisualAssets::heroFor(['featured' => 'festival', 'food-festivals' => 'food', 'music' => 'music', 'culture' => 'culture', 'family' => 'family', 'food-traditions' => 'food', 'seasonal' => 'party'][$section['id']] ?? null); @endphp
        <section aria-labelledby="{{ $section['id'] }}-heading">
            <div class="eb-home-section-head">
                <div class="eb-section-titled">
                    <img src="{{ $sectionArt['url'] }}" alt="" class="eb-section-art" width="56" height="56" loading="lazy">
                    <div>
                    <h2 id="{{ $section['id'] }}-heading" class="eb-text-section-title eb-m-0">{{ $section['title'] }}</h2>
                    @if($section['note'])<p class="eb-text-supporting iu-margin-2px-0-0">{{ $section['note'] }}</p>@endif
                    </div>
                </div>
                @if($section['more'])<a class="eb-text-label" href="{{ $section['more'] }}">See all →</a>@endif
            </div>
            <div class="eb-grid-4 eb-home-rail">
                @foreach($section['events'] as $event)
                    <x-event-card :event="$event" :stock="$stock[$event->id] ?? null" :saved="$savedIds->contains($event->id)" />
                @endforeach
            </div>
        </section>
    @endforeach

    @if($organizers->isNotEmpty())
        <section aria-labelledby="organizers-heading">
            <div class="eb-home-section-head">
                <div>
                    <h2 id="organizers-heading" class="eb-text-section-title eb-m-0">Featured organizers</h2>
                    <p class="eb-text-supporting iu-margin-2px-0-0">The hosts bringing the most upcoming events to EventBite.</p>
                </div>
            </div>
            <ul class="eb-organizer-grid">
                @foreach($organizers as $organizer)
                    <li>
                        <a href="{{ route('events.index', ['q' => $organizer['name']]) }}" class="eb-organizer-card">
                            <span class="eb-organizer-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($organizer['name'], 0, 1)) }}</span>
                            <span class="eb-organizer-info">
                                <strong>{{ $organizer['name'] }}</strong>
                                <span class="eb-text-supporting">
                                    {{ $organizer['count'] }} upcoming {{ Str::plural('event', $organizer['count']) }}@if($organizer['cities']) · {{ $organizer['cities'] }}@endif
                                </span>
                            </span>
                            <span class="eb-organizer-arrow" aria-hidden="true">→</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if($markets->isNotEmpty())
        <section aria-labelledby="markets-heading">
            <div class="eb-home-section-head">
                <h2 id="markets-heading" class="eb-text-section-title eb-m-0">Popular cities &amp; destinations</h2>
                <p class="eb-text-supporting iu-margin-2px-0-0">Cities and towns with the most upcoming events.</p>
            </div>
            <ul class="eb-home-markets">
                @foreach($markets as $m)
                    <li>
                        <a href="{{ route('events.index', ['city' => $marketValue($m)]) }}" class="eb-city-card">
                            <span class="eb-city-pin" aria-hidden="true"><x-icon name="map-pin" /></span>
                            <span><strong>{{ $m->city }}, {{ $m->state_code }}</strong><br>
                            <span class="eb-text-supporting">{{ $m->upcoming_count }} upcoming {{ Str::plural('event', $m->upcoming_count) }}</span></span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if($featured->isEmpty())
        <x-empty-state illustration="events" title="No upcoming events yet" description="Check back soon, or create an account to host your own." />
    @endif

    <section class="eb-host-cta" aria-labelledby="host-cta-heading">
        <div class="eb-host-cta-copy">
            <p class="eb-hero-kicker"><x-icon name="sparkles" size="sm" /> For organizers</p>
            <h2 id="host-cta-heading" class="eb-text-section-title iu-margin-0-0-var-space-2">Host your event on EventBite</h2>
            <p class="eb-text-supporting iu-margin-0-0-var-space-4 iu-max-width-52ch">
                Sell tickets and take food pre-orders in one place. Set your own prices, choose how guests pay,
                and keep your attendee list. Applying to host is free.
            </p>
            <ul class="eb-host-cta-points">
                <li><x-icon name="ticket" size="sm" /> Tickets, food and pickup in one checkout</li>
                <li><x-icon name="cash" size="sm" /> Cards, bank transfer, Zelle, Cash App or cash</li>
                <li><x-icon name="qr-frame" size="sm" /> QR check-in and food redemption built in</li>
            </ul>
            <div class="eb-host-cta-actions">
                <a href="{{ route('host.apply') }}" class="eb-btn eb-btn-primary">Apply to host</a>
                <a href="{{ route('register') }}" class="eb-btn eb-btn-secondary">Create free account</a>
            </div>
        </div>
        @php $hostArt = \App\Support\VisualAssets::illustration('ticket') ?? \App\Support\VisualAssets::heroFor('festival'); @endphp
        <img src="{{ $hostArt['url'] }}" alt="" class="eb-host-cta-art" width="220" height="160" loading="lazy">
    </section>
</div>
@endsection
