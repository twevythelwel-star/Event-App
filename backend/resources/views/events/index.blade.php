@extends('layouts.app')

@section('title', 'EventBite — Live Music, Food & Culture')
@section('page-title', 'Event Discovery')

@section('meta-description')
    {{ \App\Services\Seo\MetaDescriptionService::forEventsListing() }}
@endsection

@push('canonical')
    <x-canonical :url="route('events.index', request()->only(['q', 'kind', 'category', 'bucket', 'city', 'state', 'zip', 'from', 'to', 'date', 'price_min', 'price_max', 'free', 'available', 'near', 'sort']))" />
@endpush


@push('breadcrumbs')
    <x-breadcrumbs :items="[
        ['name' => 'Home', 'url' => route('home')],
        ['name' => 'Events', 'url' => route('events.index')],
    ]" />
@endpush

@section('content')
    {{-- Event discovery catalog styles live in public/css/07-page-specific.css. --}}

<div class="discovery-root" id="event-discovery-page">
    <!-- 1. Discovery Header -->
    <header class="discovery-header">
        <div class="discovery-header-inner">
            <div>
                <div class="discovery-greeting-badge">
                    <x-icon name="ticket" size="sm" />
                    <span>EventBite Discovery</span>
                </div>
                <h1 class="discovery-title" id="discovery-header-greeting">
                    @auth
                        Hello, {{ Auth::user()->name }}!
                    @else
                        Discover Events Across the U.S.
                    @endauth
                </h1>
                <p class="discovery-subtitle">
                    @auth
                        Discover food, music, culture, and community events near you.
                    @else
                        Explore diverse food, music, cultural, and community events across the United States.
                    @endauth
                </p>
            </div>

            <!-- Profile / Account Actions -->
            <div style="display: flex; align-items: center; gap: 12px;">
                @auth
                    <div style="display: flex; align-items: center; gap: 10px; background: var(--color-surface-elevated); border: 1px solid rgba(255, 255, 255, 0.15); border-radius: 9999px; padding: 5px 14px 5px 6px;">
                        <div style="width: 32px; height: 32px; border-radius: 50%; background: linear-gradient(135deg, var(--color-purple) 0%, var(--color-purple-text) 100%); display: flex; align-items: center; justify-content: center; font-weight: 700; color: var(--color-legacy-heading); font-size: 0.85rem;">
                            {{ strtoupper(substr(Auth::user()->name, 0, 1)) }}
                        </div>
                        <div style="text-align: left;">
                            <div style="font-size: 0.82rem; font-weight: 700; color: var(--color-legacy-heading); line-height: 1.2;">{{ Auth::user()->name }}</div>
                            <div style="font-size: 0.68rem; color: var(--color-success); font-weight: 600;">● Online</div>
                        </div>
                    </div>
                @else
                    <a href="{{ route('login') }}" style="background: transparent; border: 1px solid rgba(255, 255, 255, 0.2); border-radius: 9999px; padding: 7px 16px; font-size: 0.82rem; font-weight: 600; color: var(--color-text-primary); text-decoration: none;">
                        Sign In
                    </a>
                    <a href="{{ route('register') }}" class="btn-gradient-cta" style="padding: 7px 18px; font-size: 0.82rem; border-radius: 9999px;">
                        Get Started
                    </a>
                @endauth

                <button type="button" data-csp-click="reload" title="Refresh Catalog" style="background: rgba(255, 255, 255, 0.08); border: 1px solid rgba(255, 255, 255, 0.15); border-radius: 50%; width: 36px; height: 36px; display: flex; align-items: center; justify-content: center; color: var(--color-legacy-muted); cursor: pointer;">
                    <span class="sr-only">Refresh event catalog</span>
                    <x-icon name="search" size="sm" aria-label="Refresh event catalog" />
                </button>
            </div>
        </div>
    </header>

    <div style="max-width: 1240px; margin: 0 auto; padding: 24px 24px 40px;">
        <!-- 2. Search Area with Rounded Search Field and Selectors -->
        <div class="discovery-search-card">
            <div class="discovery-search-input-wrap" style="position: relative;">
                <span class="discovery-search-icon"><x-icon name="search" size="sm" /></span>
                <input
                    type="text"
                    id="events-search-input"
                    aria-label="Search events, cities, towns, food or hosts"
                    placeholder="Search events, cities, towns, food or hosts..."
                    value="{{ $filters['q'] ?? '' }}"
                    autocomplete="off"
                    data-csp-input="scheduleServerSearch"
                />
                <div id="search-suggestions" role="listbox" aria-label="Search suggestions"
                     style="display:none; position:absolute; top:100%; left:0; right:0; z-index:30; background:var(--color-surface-elevated); border:1px solid var(--color-border-strong); border-radius:12px; box-shadow:var(--shadow-lg, 0 8px 24px rgba(0,0,0,.25)); margin-top:4px; max-height:320px; overflow:auto;"></div>
            </div>

            <div class="discovery-selectors-bar">
                <div style="display: flex; flex-wrap: wrap; gap: 10px; align-items: center;">
                    <div style="display: flex; align-items: center; gap: 6px;">
                        <x-icon name="map-pin" size="sm" />
                        <select id="filter-state" class="discovery-select" aria-label="Filter by state" data-csp-change="applyFilters">
                            <option value="all" @selected(($filters['state'] ?? '') === '')>All states & territories</option>
                            @foreach($states as $state)
                                <option value="{{ $state->code }}" @selected(($filters['state'] ?? '') === $state->code)>{{ $state->name }}</option>
                            @endforeach
                        </select>
                        <select id="filter-city" class="discovery-select" aria-label="Filter by city" data-csp-change="applyFilters">
                            <option value="all" @selected(($filters['city'] ?? '') === '')>All cities and towns</option>
                            @foreach($markets as $market)
                                <option value="{{ $market->state_code }}:{{ strtolower($market->city) }}" data-state="{{ $market->state_code }}" @selected(($filters['city'] ?? '') !== '' && ($filters['state'] ?? '') === $market->state_code && strtolower($filters['city']) === strtolower($market->city))>{{ $market->city }}, {{ $market->state_code }}</option>
                            @endforeach
                            @foreach($events->whereNotNull('city')->unique(fn ($event) => strtolower($event->city) . ':' . $event->state_code) as $event)
                                @if(!$markets->contains(fn ($market) => strtolower($market->city) === strtolower($event->city) && $market->state_code === $event->state_code))
                                    <option value="{{ $event->state_code }}:{{ strtolower($event->city) }}" data-state="{{ $event->state_code }}" @selected(($filters['city'] ?? '') !== '' && ($filters['state'] ?? '') === $event->state_code && strtolower($filters['city']) === strtolower($event->city))>{{ $event->city }}, {{ $event->state_code }}</option>
                                @endif
                            @endforeach
                        </select>
                        <input id="filter-zip" class="discovery-select" inputmode="numeric" maxlength="10" placeholder="ZIP code" value="{{ $filters['zip'] ?? '' }}" data-csp-input="scheduleServerSearch" aria-label="Filter by ZIP code">
                    </div>

                    <div style="display: flex; align-items: center; gap: 6px;">
                        <x-icon name="calendar" size="sm" />
                        <select id="filter-date" class="discovery-select" aria-label="Filter by date" data-csp-change="applyFilters">
                            <option value="all" @selected(empty($filters['from']) && empty($filters['to']))>All Dates</option>
                            <option value="weekend" @selected(request('date') === 'weekend')>This Weekend</option>
                        </select>
                        <input id="filter-date-from" class="discovery-select" type="date" aria-label="Events from date" value="{{ $filters['from'] ?? '' }}" data-csp-change="applyFilters">
                        <input id="filter-date-to" class="discovery-select" type="date" aria-label="Events through date" value="{{ $filters['to'] ?? '' }}" data-csp-change="applyFilters">
                    </div>
                    <div style="display: flex; align-items: center; gap: 6px;">
                        <x-icon name="culture" size="sm" />
                        <select id="filter-tradition" class="discovery-select" aria-label="Filter by cuisine or tradition" data-csp-change="applyFilters">
                            <option value="">All cuisines &amp; traditions</option>
                            @foreach((array) config('traditions', []) as $traditionKey => $tradition)
                                <option value="{{ $traditionKey }}" @selected(($filters['tradition'] ?? '') === $traditionKey)>{{ $tradition['label'] ?? $traditionKey }}</option>
                            @endforeach
                        </select>
                    </div>
                    <input id="filter-price-min" class="discovery-select" type="number" min="0" step="0.01" placeholder="Min price $" aria-label="Minimum event price" value="{{ $filters['price_min'] ?? '' }}" data-csp-input="scheduleServerSearch">
                    <input id="filter-price-max" class="discovery-select" type="number" min="0" step="0.01" placeholder="Max price $" aria-label="Maximum event price" value="{{ $filters['price_max'] ?? '' }}" data-csp-input="scheduleServerSearch">
                    <label style="font-size:0.8rem;color:var(--color-legacy-body)"><input id="filter-available" type="checkbox" @checked($filters['available'] ?? false) data-csp-change="applyFilters"> Taking orders</label>
                    <label style="font-size:0.8rem;color:var(--color-legacy-body)"><input id="filter-free" type="checkbox" @checked($filters['free'] ?? false) data-csp-change="applyFilters"> Free</label>
                    <select id="filter-sort" class="discovery-select" aria-label="Sort events" data-csp-change="applyFilters">
                        <option value="date" @selected(($filters['sort'] ?? 'date') === 'date')>Soonest first</option>
                        <option value="price_asc" @selected(($filters['sort'] ?? '') === 'price_asc')>Price: low to high</option>
                        <option value="price_desc" @selected(($filters['sort'] ?? '') === 'price_desc')>Price: high to low</option>
                        <option value="distance" @selected(($filters['sort'] ?? '') === 'distance')>Nearest first</option>
                    </select>
                    <button type="button" id="btn-near-me" data-csp-click="nearMe" class="discovery-select" style="cursor:pointer;">
                        <x-icon name="map-pin" size="sm" /> Near me
                    </button>
                    @if($filters['near'] ?? null)
                        <button type="button" data-csp-click="clearNear" class="discovery-select" style="cursor:pointer;">Clear location</button>
                    @endif
                </div>

                <div role="status" aria-live="polite" aria-atomic="true" style="font-size: 0.8rem; color: var(--color-legacy-muted); font-weight: 600;">
                    Showing <strong style="color: var(--color-legacy-heading);" id="events-count">{{ $events->total() }}</strong> events
                </div>
            </div>
        </div>

        <!-- 3. Category Shortcuts (4 prominent circular buttons) -->
        <div style="margin-bottom: 12px; display: flex; justify-content: space-between; align-items: center;">
            <h2 style="font-size: 1.05rem; font-weight: 800; color: var(--color-legacy-heading); margin: 0;">Explore by Category</h2>
            <button type="button" data-csp-click="selectCategory" data-csp-args='["all"]' id="btn-cat-clear" style="background: none; border: none; color: var(--color-purple-text); font-size: 0.8rem; font-weight: 600; cursor: pointer;">
                View All
            </button>
        </div>

        <div class="category-shortcuts-grid">
            <!-- Music -->
            <button type="button" class="category-btn cat-music" data-csp-click="selectCategory" data-csp-args='["music"]' id="cat-btn-music">
                <div class="category-icon-circle"><x-icon name="music" /></div>
                <div style="font-size: 0.85rem; font-weight: 700; color: var(--color-legacy-heading);">Music</div>
                <div style="font-size: 0.68rem; color: var(--color-legacy-muted);">Concerts, DJs & live sets</div>
            </button>

            <!-- Food -->
            <button type="button" class="category-btn cat-food" data-csp-click="selectCategory" data-csp-args='["food"]' id="cat-btn-food">
                <div class="category-icon-circle"><x-icon name="utensils" /></div>
                <div style="font-size: 0.85rem; font-weight: 700; color: var(--color-legacy-heading);">Food</div>
                <div style="font-size: 0.68rem; color: var(--color-legacy-muted);">Festivals & Cookouts</div>
            </button>

            <!-- Sports -->
            <button type="button" class="category-btn cat-sports" data-csp-click="selectCategory" data-csp-args='["sports"]' id="cat-btn-sports">
                <div class="category-icon-circle"><x-icon name="sports" /></div>
                <div style="font-size: 0.85rem; font-weight: 700; color: var(--color-legacy-heading);">Sports</div>
                <div style="font-size: 0.68rem; color: var(--color-legacy-muted);">Games & Fitness</div>
            </button>

            <!-- Culture -->
            <button type="button" class="category-btn cat-culture" data-csp-click="selectCategory" data-csp-args='["culture"]' id="cat-btn-culture">
                <div class="category-icon-circle"><x-icon name="culture" /></div>
                <div style="font-size: 0.85rem; font-weight: 700; color: var(--color-legacy-heading);">Culture</div>
                <div style="font-size: 0.68rem; color: var(--color-legacy-muted);">Heritage & Parades</div>
            </button>
        </div>

        <!-- Faceted filters: server-side counts for categories, states and cities -->
        @php
            $facetLinks = function (array $extra) {
                return route('events.index', array_filter(array_merge(request()->query(), $extra), fn ($v) => $v !== null && $v !== '' && $v !== 'all'));
            };
        @endphp
        @if(($facets['categories'] ?? collect())->isNotEmpty() || ($facets['states'] ?? collect())->isNotEmpty() || ($facets['cities'] ?? collect())->isNotEmpty())
            <div style="margin: 4px 0 16px; display: flex; flex-wrap: wrap; gap: 8px; align-items: center;">
                <span class="eb-text-label" style="font-size:.75rem;">Filters:</span>
                @foreach(($facets['categories'] ?? []) as $facet)
                    <a href="{{ $facetLinks(['category' => $facet->key]) }}"
                       class="eb-badge {{ ($filters['category'] ?? '') === $facet->key ? 'eb-badge-success' : 'eb-badge-neutral' }}">
                        {{ $facet->label }} · {{ $facet->count }}
                    </a>
                @endforeach
                @foreach(array_slice(($facets['cities'] ?? [])->all(), 0, 8) as $facet)
                    <a href="{{ $facetLinks(['city' => $facet->key, 'state' => $facet->state_code]) }}"
                       class="eb-badge {{ ($filters['city'] ?? '') === $facet->key ? 'eb-badge-success' : 'eb-badge-neutral' }}">
                        {{ $facet->label }}, {{ $facet->state_code }} · {{ $facet->count }}
                    </a>
                @endforeach
                @foreach(array_slice(($facets['states'] ?? [])->all(), 0, 8) as $facet)
                    <a href="{{ $facetLinks(['state' => $facet->key]) }}"
                       class="eb-badge {{ ($filters['state'] ?? '') === $facet->key ? 'eb-badge-success' : 'eb-badge-neutral' }}">
                        {{ $facet->key }} · {{ $facet->count }}
                    </a>
                @endforeach
                @if(collect(request()->query())->except(['page'])->isNotEmpty())
                    <a href="{{ route('events.index') }}" class="eb-badge eb-badge-warning">Clear all</a>
                @endif
            </div>
        @endif

        <!-- 4. Featured Events (Large Image-Led Card) -->
        @php
            $featuredEvent = $events->first();
        @endphp
        @if($featuredEvent)
        @php
            $featuredCover = $featuredEvent->coverImage();
            $featuredAvailability = \App\Support\EventListing::availability($featuredEvent, $stock[$featuredEvent->id] ?? null);
            $featuredPrice = \App\Support\EventListing::fromPriceText($featuredEvent, $stock[$featuredEvent->id] ?? null);
            $featuredLocation = \App\Support\EventListing::location($featuredEvent);
            $featuredBadgeTone = ['success' => 'eb-badge-success', 'danger' => 'eb-badge-error', 'warning' => 'eb-badge-warning'][$featuredAvailability['tone']] ?? 'eb-badge-info';
        @endphp
        <div style="margin-bottom: 12px; display: flex; align-items: center; gap: 8px;">
            <x-icon name="sparkles" size="lg" />
            <h2 style="font-size: 1.1rem; font-weight: 800; color: var(--color-legacy-heading); margin: 0;">Featured Event</h2>
        </div>

        <div class="featured-event-card" id="primary-featured-card">
            <div class="featured-event-img-wrap">
                <x-responsive-image :image="$featuredCover" :style="'object-position:' . e($featuredEvent->flyer_position ?: '50% 50%')" sizes="(min-width: 1024px) 600px, 100vw" />
                <div class="featured-event-overlay"></div>
                <x-image-label :image="$featuredCover" />
                <div class="featured-badge-pill">
                    <div style="display: flex; flex-wrap: wrap; gap: 8px;">
                        <span class="featured-badge-tag"><x-icon name="star" size="sm" /> FEATURED</span>
                        @if($featuredEvent->category)
                            <span class="eb-badge eb-badge-info">{{ $featuredEvent->category }}</span>
                        @endif
                    </div>
                    <span class="eb-badge {{ $featuredBadgeTone }}">
                        <span class="eb-badge-dot" aria-hidden="true"></span>
                        <span>{{ $featuredAvailability['label'] }}</span>
                    </span>
                </div>
                <div style="position: absolute; bottom: 16px; left: 18px; right: 18px; z-index: 2;">
                    @if($featuredEvent->tagline)
                        <div style="font-size: 0.7rem; font-weight: 700; text-transform: uppercase; color: var(--color-legacy-body);">Highlight</div>
                        <div style="font-size: 0.95rem; font-weight: 700; color: var(--color-legacy-heading);">{{ $featuredEvent->tagline }}</div>
                    @endif
                </div>
            </div>

            <div class="featured-event-body">
                <div>
                    <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 8px; font-size: 0.82rem; color: var(--color-accent); font-weight: 700; margin-bottom: 8px;">
                        @if($featuredEvent->date_str)
                            <span><x-icon name="calendar" size="sm" /> {{ $featuredEvent->date_str }}</span>
                        @endif
                        @if($featuredEvent->date_str && $featuredEvent->time_str)
                            <span aria-hidden="true">&bull;</span>
                        @endif
                        @if($featuredEvent->time_str)
                            <span><x-icon name="clock" size="sm" /> {{ $featuredEvent->time_str }}</span>
                        @endif
                    </div>

                    <h3 style="font-size: 1.45rem; font-weight: 800; color: var(--color-legacy-heading); line-height: 1.25; margin: 0 0 10px;">
                        {{ $featuredEvent->title }}
                    </h3>

                    @if($featuredEvent->summary || $featuredEvent->description || $featuredEvent->tagline)
                        <p class="eb-clamp-2" style="font-size: 0.88rem; color: var(--color-text-secondary); line-height: 1.55; margin: 0 0 16px;">
                            {{ $featuredEvent->summary ?: ($featuredEvent->description ?: $featuredEvent->tagline) }}
                        </p>
                    @endif

                    @if($featuredEvent->venue_name || $featuredLocation !== '')
                        <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 6px; font-size: 0.84rem; color: var(--color-text-secondary); margin-bottom: 16px;">
                            <x-icon name="map-pin" size="sm" />
                            @if($featuredEvent->venue_name)
                                <span style="font-weight: 700; color: var(--color-text-primary);">{{ $featuredEvent->venue_name }}</span>
                            @endif
                            @if($featuredLocation !== '')
                                <span>({{ $featuredLocation }})</span>
                            @elseif($featuredEvent->venue_address)
                                <span>({{ $featuredEvent->venue_address }})</span>
                            @endif
                        </div>
                    @endif

                    @if($featuredEvent->organizer_name)
                        <div style="font-size: 0.78rem; color: var(--color-text-muted); margin-bottom: 12px;">
                            Hosted by <strong style="color: var(--color-text-secondary);">{{ $featuredEvent->organizer_name }}</strong>
                        </div>
                    @endif
                </div>

                <div>
                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 12px 16px; background: var(--color-surface-recessed); border-radius: 14px; margin-bottom: 16px; border: 1px solid var(--color-border-strong); box-shadow: var(--shadow-3d-inset);">
                        <div>
                            <div style="font-size: 0.72rem; color: var(--color-text-secondary); font-weight: 600;">Tickets</div>
                            <div style="font-size: 1.05rem; font-weight: 800; color: var(--color-text-primary); font-variant-numeric: tabular-nums;">
                                {{ $featuredPrice ?? $featuredAvailability['label'] }}
                            </div>
                        </div>
                        <div style="text-align: right;">
                            <span class="eb-badge {{ $featuredBadgeTone }}">
                                <span class="eb-badge-dot" aria-hidden="true"></span>
                                <span>{{ $featuredAvailability['label'] }}</span>
                            </span>
                            @if($featuredEvent->supports_food_ordering)
                                <div style="font-size: 0.72rem; color: var(--color-accent); font-weight: 700; margin-top: 4px;">
                                    <x-icon name="utensils" size="sm" /> Advance food menu available
                                </div>
                            @endif
                        </div>
                    </div>

                    <a href="{{ route('events.show', $featuredEvent->id) }}" class="btn-gradient-cta" style="width: 100%; box-sizing: border-box;" id="btn-featured-view-cta">
                        <span>View Event &amp; Menu</span>
                        <x-icon name="arrow-right" size="sm" />
                    </a>
                </div>
            </div>
        </div>
        @endif

        <!-- 5. Coming Up (Horizontal Collection) -->
        <div style="margin-bottom: 14px; display: flex; align-items: center; justify-content: space-between;">
            <div style="display: flex; align-items: center; gap: 8px;">
                <x-icon name="calendar" size="lg" />
                <h2 style="font-size: 1.1rem; font-weight: 800; color: var(--color-legacy-heading); margin: 0;">Coming Up</h2>
            </div>
            <span style="font-size: 0.78rem; color: var(--color-text-secondary);">Next on the calendar</span>
        </div>

        <div class="trending-scroll-container" id="trending-container">
            @foreach($events->take(6) as $idx => $trend)
                @php
                    $trendCover = $trend->coverImage();
                    $trendAvailability = \App\Support\EventListing::availability($trend, $stock[$trend->id] ?? null);
                    $trendPrice = \App\Support\EventListing::fromPriceText($trend, $stock[$trend->id] ?? null);
                    $trendLocation = \App\Support\EventListing::location($trend);
                    $trendBadge = ['success' => 'eb-badge-success', 'danger' => 'eb-badge-error', 'warning' => 'eb-badge-warning'][$trendAvailability['tone']] ?? 'eb-badge-info';
                @endphp
                <article class="trending-card">
                    <a href="{{ route('events.show', $trend->id) }}" class="eb-card-link" style="display: flex; flex-direction: column; height: 100%;" aria-label="{{ $trend->title }}: view event details">
                        <div class="trending-card-media">
                            <x-responsive-image :image="$trendCover" alt="" :style="'object-position:' . e($trend->flyer_position ?: '50% 50%')" sizes="300px" />
                            <div class="eb-event-card-scrim"></div>
                            <x-image-label :image="$trendCover" />
                            @if($trend->category)
                                <span class="eb-card-chip eb-badge eb-badge-info">{{ $trend->category }}</span>
                            @endif
                            <span class="eb-card-chip eb-card-chip-end eb-badge {{ $trendBadge }}">
                                <span class="eb-badge-dot" aria-hidden="true"></span>
                                <span>{{ $trendAvailability['label'] }}</span>
                            </span>
                        </div>
                        <div style="padding: 16px; display: flex; flex-direction: column; flex: 1; justify-content: space-between; gap: 10px;">
                            <div>
                                <div style="font-size: 0.75rem; color: var(--color-accent); font-weight: 700; margin-bottom: 4px;">
                                    <x-icon name="calendar" size="sm" /> {{ $trend->date_str }}
                                </div>
                                <h3 style="font-size: 0.96rem; font-weight: 800; color: var(--color-legacy-heading); line-height: 1.3; margin: 0 0 6px;" class="eb-clamp-2">
                                    {{ $trend->title }}
                                </h3>
                                @if($trend->venue_name || $trendLocation !== '')
                                    <div style="font-size: 0.78rem; color: var(--color-text-secondary);" class="eb-clamp-2">
                                        <x-icon name="map-pin" size="sm" /> {{ implode(' · ', array_filter([$trend->venue_name, $trendLocation])) }}
                                    </div>
                                @endif
                            </div>

                            <div class="eb-event-card-footer">
                                <span class="eb-text-price">{{ $trendPrice ?? 'Tickets not on sale' }}</span>
                                <span class="eb-event-card-cta" aria-hidden="true">Details <span class="eb-event-card-cta-arrow">→</span></span>
                            </div>
                        </div>
                    </a>
                </article>
            @endforeach
        </div>

        <!-- 6. All Events Grid (Search & Filter Results) -->
        <div style="margin-bottom: 14px; display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap;">
            <h2 style="font-size: 1.1rem; font-weight: 800; color: var(--color-legacy-heading); margin: 0;">All Events</h2>
            <div style="display: flex; align-items: center; gap: 12px; flex-wrap: wrap;">
                <span style="font-size: 0.78rem; color: var(--color-purple-text); font-weight: 600;" id="active-category-display">
                    Category: All
                </span>
                @php $mapReady = $events->contains(fn ($e) => $e->latitude !== null && $e->longitude !== null); @endphp
                <div class="eb-view-toggle" role="group" aria-label="Choose how to browse results">
                    <button type="button" class="eb-view-btn active" data-view="grid" aria-pressed="true" title="Grid view">
                        <x-icon name="events" size="sm" /><span class="sr-only">Grid view</span>
                    </button>
                    <button type="button" class="eb-view-btn" data-view="list" aria-pressed="false" title="List view">
                        <x-icon name="menu" size="sm" /><span class="sr-only">List view</span>
                    </button>
                    @if($mapReady)
                        <button type="button" class="eb-view-btn" data-view="map" aria-pressed="false" title="Map view">
                            <x-icon name="map-pin" size="sm" /><span class="sr-only">Map view</span>
                        </button>
                    @endif
                </div>
            </div>
        </div>

        <div class="discovery-grid" id="events-grid" data-view="grid">
            @foreach($events as $event)
                @php
                    $eventCategory = strtolower((string) ($event->category ?? 'community'));
                    $catType = str_contains($eventCategory, 'food') ? 'food' : (str_contains($eventCategory, 'music') ? 'music' : (str_contains($eventCategory, 'sport') ? 'sports' : (str_contains($eventCategory, 'cultur') || str_contains($eventCategory, 'heritage') ? 'culture' : 'community')));
                    $fromMinor = \App\Support\EventListing::fromPriceMinor($event, $stock[$event->id] ?? null);
                    $availability = \App\Support\EventListing::availability($event, $stock[$event->id] ?? null);
                    $search = \App\Services\Discovery\HomeSections::text($event) . ' ' . strtolower(implode(' ', array_filter([
                        $event->venue_name, $event->venue_address, $event->city, $event->state_code, $event->zip_code, $event->organizer_name,
                        implode(' ', \App\Services\Discovery\HomeSections::traditions($event)),
                    ])));
                @endphp
                <div class="event-item-card" data-search="{{ $search }}" data-category="{{ $catType }}" data-date="{{ $event->date_str ?? '' }}" data-event-date="{{ substr((string) ($event->event_date_iso ?? ''), 0, 10) }}" data-state="{{ $event->state_code ?? '' }}" data-city="{{ strtolower($event->city ?? '') }}" data-zip="{{ $event->zip_code ?? '' }}" data-price="{{ $fromMinor === null ? '' : \App\Support\Money::ofMinor($fromMinor, $event->currency ?: 'USD')->toDecimalString() }}" data-available="{{ in_array($availability['key'], ['on_sale', 'food'], true) ? '1' : '0' }}" data-lat="{{ $event->latitude }}" data-lng="{{ $event->longitude }}" data-title="{{ $event->title }}" data-url="{{ route('events.show', $event->id) }}">
                    <x-event-card :event="$event" :stock="$stock[$event->id] ?? null" :saved="($savedEventIds ?? collect())->contains($event->id)" />
                </div>
            @endforeach
        </div>
        <div id="events-map" role="region" aria-label="Interactive map of events" data-pins='@json($mapPins ?? [])' hidden></div>
        <noscript><p style="font-size:0.8rem;color:var(--color-legacy-muted);">Map view needs JavaScript; the list above shows every event.</p></noscript>
        <nav aria-label="Event result pages" style="margin: 20px 0;">
            {{ $events->links() }}
        </nav>

        <!-- Empty Results State -->
        <div id="no-events-found" style="display: none; background: var(--color-surface-elevated); border: 1px dashed var(--color-border-strong); border-radius: 20px; padding: 44px 20px; text-align: center; margin: 20px 0;">
            <img src="{{ \App\Support\VisualAssets::emptyState('events') }}" alt="" class="eb-empty-state-art" width="200" height="138" loading="lazy">
            <h3 style="font-size: 1.2rem; font-weight: 700; color: var(--color-legacy-heading); margin-bottom: 6px;">No Events Found</h3>
            <p style="font-size: 0.85rem; color: var(--color-legacy-muted); margin-bottom: 16px;">Try adjusting your search terms or clearing your location and date filters.</p>
            <button type="button" data-csp-click="clearAllFilters" class="btn-gradient-cta" style="padding: 8px 20px; font-size: 0.82rem; border-radius: 9999px;">
                Clear All Filters
            </button>
        </div>
    </div>

    <script nonce="{{ $cspNonce ?? '' }}">
        document.addEventListener('DOMContentLoaded', () => {
            const bar = document.querySelector('.eb-customer-bottom-nav');
            if (!bar) return;
            bar.querySelectorAll('.eb-customer-nav-item').forEach(link => {
                const label = link.querySelector('span')?.textContent?.trim();
                if (label === 'Explore') link.addEventListener('click', event => { event.preventDefault(); focusSearch(); });
            });
        });
    </script>
</div>

<script nonce="{{ $cspNonce ?? '' }}">
    // Server-side faceted discovery: every control updates the URL (which is the shareable
    // state) and the server returns the filtered, paginated catalog.
    let searchTimer = null;

    function currentParams() {
        const params = new URLSearchParams();
        const q = document.getElementById('events-search-input').value.trim();
        if (q) params.set('q', q);

        const state = document.getElementById('filter-state').value;
        const city = document.getElementById('filter-city').value;
        const zip = document.getElementById('filter-zip').value.trim();
        const datePreset = document.getElementById('filter-date').value;
        const dateFrom = document.getElementById('filter-date-from').value;
        const dateTo = document.getElementById('filter-date-to').value;
        const priceMin = document.getElementById('filter-price-min').value;
        const priceMax = document.getElementById('filter-price-max').value;
        const sort = document.getElementById('filter-sort') ? document.getElementById('filter-sort').value : 'date';
        const tradition = document.getElementById('filter-tradition') ? document.getElementById('filter-tradition').value : '';
        const bucket = document.body.dataset.activeBucket || '';

        if (state !== 'all') params.set('state', state);
        if (city !== 'all') {
            const parts = city.split(':');
            const cityState = parts[0];
            const cityName = parts.slice(1).join(':');
            params.set('city', cityName);
            if (cityState) params.set('state', cityState);
        }
        if (zip) params.set('zip', zip);
        if (datePreset === 'weekend') params.set('date', 'weekend');
        if (dateFrom) params.set('from', dateFrom);
        if (dateTo) params.set('to', dateTo);
        if (priceMin) params.set('price_min', priceMin);
        if (priceMax) params.set('price_max', priceMax);
        if (document.getElementById('filter-available').checked) params.set('available', '1');
        if (document.getElementById('filter-free').checked) params.set('free', '1');
        if (sort && sort !== 'date') params.set('sort', sort);
        if (bucket) params.set('bucket', bucket);
        if (tradition) params.set('tradition', tradition);
        if (window.__ebNear) params.set('near', window.__ebNear);

        const str = params.toString();
        return str ? '?' + str : '';
    }

    function navigate() {
        const target = '/events' + currentParams();
        if (target === '/events' + window.location.search) return;
        window.location.href = target + '#events-grid';
    }

    function applyFilters() {
        clearTimeout(searchTimer);
        navigate();
    }

    function scheduleServerSearch() {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(navigate, 450);
    }

    function selectCategory(category) {
        // Category shortcuts map to the server-side "bucket" facet (category text groups).
        const bucket = category === 'all' ? '' : category;
        if ((document.body.dataset.activeBucket || '') === bucket) {
            document.body.dataset.activeBucket = '';
        } else {
            document.body.dataset.activeBucket = bucket;
        }
        document.querySelectorAll('.category-btn').forEach(btn => btn.classList.remove('active'));
        if (document.body.dataset.activeBucket) {
            const activeBtn = document.getElementById('cat-btn-' + document.body.dataset.activeBucket);
            if (activeBtn) activeBtn.classList.add('active');
        }
        applyFilters();
    }

    function nearMe() {
        if (!navigator.geolocation) {
            alert('Location is not available in this browser.');
            return;
        }
        navigator.geolocation.getCurrentPosition(function (pos) {
            window.__ebNear = pos.coords.latitude.toFixed(5) + ',' + pos.coords.longitude.toFixed(5);
            const sortSel = document.getElementById('filter-sort');
            if (sortSel) sortSel.value = 'distance';
            applyFilters();
        }, function () {
            alert('Could not get your location. Please allow location access and try again.');
        }, { timeout: 10000, maximumAge: 300000 });
    }

    function clearNear() {
        window.__ebNear = null;
        applyFilters();
    }

    function clearAllFilters() {
        window.__ebNear = null;
        window.location.href = '/events';
    }

    // ---- Type-ahead suggestions ----
    let suggestTimer = null;
    const searchInput = document.getElementById('events-search-input');
    const suggestBox = document.getElementById('search-suggestions');

    function hideSuggestions() { suggestBox.style.display = 'none'; suggestBox.innerHTML = ''; }

    function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, function (ch) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
        });
    }

    function renderSuggestions(data) {
        let html = '';
        (data.events || []).forEach(function (e) {
            html += '<a role="option" href="' + e.url + '" style="display:block;padding:8px 12px;color:inherit;text-decoration:none;font-size:.85rem;">' +
                '<strong>' + escapeHtml(e.title) + '</strong><br><span style="color:var(--color-legacy-muted);font-size:.75rem;">' +
                escapeHtml([e.city, e.state].filter(Boolean).join(', ')) + '</span></a>';
        });
        (data.categories || []).forEach(function (c) {
            html += '<button type="button" data-suggest-q="' + escapeHtml(c.label) + '" style="display:block;width:100%;text-align:left;padding:8px 12px;background:none;border:none;font-size:.85rem;cursor:pointer;color:var(--color-legacy-body);">Category: ' + escapeHtml(c.label) + ' (' + c.count + ')</button>';
        });
        (data.cities || []).forEach(function (c) {
            html += '<button type="button" data-suggest-city="' + escapeHtml(c.label.toLowerCase()) + '" data-suggest-state="' + escapeHtml(c.state || '') + '" style="display:block;width:100%;text-align:left;padding:8px 12px;background:none;border:none;font-size:.85rem;cursor:pointer;color:var(--color-legacy-body);">' + escapeHtml(c.label) + (c.state ? ', ' + escapeHtml(c.state) : '') + ' (' + c.count + ')</button>';
        });
        if (!html) { hideSuggestions(); return; }
        suggestBox.innerHTML = html;
        suggestBox.style.display = 'block';
    }

    if (searchInput && suggestBox) {
        searchInput.addEventListener('input', function () {
            clearTimeout(suggestTimer);
            const q = searchInput.value.trim();
            if (q.length < 2) { hideSuggestions(); return; }
            suggestTimer = setTimeout(function () {
                fetch('/events/suggest?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } })
                    .then(function (r) { return r.ok ? r.json() : null; })
                    .then(function (data) { if (data) renderSuggestions(data); })
                    .catch(function () { hideSuggestions(); });
            }, 250);
        });
        suggestBox.addEventListener('click', function (event) {
            const cat = event.target.closest('[data-suggest-q]');
            const city = event.target.closest('[data-suggest-city]');
            if (cat) {
                searchInput.value = cat.dataset.suggestQ;
                hideSuggestions();
                applyFilters();
            } else if (city) {
                const stateSel = document.getElementById('filter-state');
                const citySel = document.getElementById('filter-city');
                if (city.dataset.suggestState) stateSel.value = city.dataset.suggestState;
                const wanted = ':' + city.dataset.suggestCity;
                const opt = [...citySel.options].find(o => o.value.toLowerCase().endsWith(wanted));
                if (opt) citySel.value = opt.value;
                hideSuggestions();
                applyFilters();
            }
        });
        document.addEventListener('click', function (event) {
            if (!suggestBox.contains(event.target) && event.target !== searchInput) hideSuggestions();
        });
    }

    // Restore active state from the URL (kind/category, near-me).
    document.addEventListener('DOMContentLoaded', function () {
        const params = new URLSearchParams(window.location.search);
        const bucket = params.get('bucket') || '';
        if (bucket) {
            document.body.dataset.activeBucket = bucket;
            const btn = document.getElementById('cat-btn-' + bucket);
            if (btn) btn.classList.add('active');
        }
        if (params.get('near')) {
            window.__ebNear = params.get('near');
        }
    });

    // ---- Grid / list / map browsing ----
    // The choice is a view preference, not a filter: it lives in localStorage (and ?view= on first
    // load) and never touches the server-rendered result set.
    (function () {
        const grid = document.getElementById('events-grid');
        const mapEl = document.getElementById('events-map');
        const buttons = document.querySelectorAll('.eb-view-btn');
        if (!grid || !buttons.length) return;

        let map = null, mapLoading = false;

        function applyView(view) {
            grid.dataset.view = view;
            grid.classList.toggle('view-list', view === 'list');
            const showMap = view === 'map';
            grid.hidden = showMap;
            if (mapEl) mapEl.hidden = !showMap;
            buttons.forEach(btn => {
                const active = btn.dataset.view === view;
                btn.classList.toggle('active', active);
                btn.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
            try { localStorage.setItem('eb-discovery-view', view); } catch (e) {}
            if (showMap) initMap();
        }

        function escapeHtml(s) {
            return String(s).replace(/[&<>"']/g, function (ch) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
            });
        }

        function initMap() {
            if (map || mapLoading || !mapEl) return;
            const pageIds = new Set(
                Array.from(document.querySelectorAll('.event-item-card'))
                    .filter(el => el.style.display !== 'none')
                    .map(el => el.dataset.url)
            );
            let catalogPins = [];
            try {
                catalogPins = JSON.parse(mapEl.dataset.pins || '[]');
            } catch (e) {
                catalogPins = [];
            }
            const domPoints = Array.from(document.querySelectorAll('.event-item-card[data-lat][data-lng]'))
                .filter(el => el.style.display !== 'none')
                .map(el => ({
                    lat: parseFloat(el.dataset.lat),
                    lng: parseFloat(el.dataset.lng),
                    title: el.dataset.title || 'Event',
                    venue: el.dataset.city ? (el.dataset.city + (el.dataset.state ? ', ' + el.dataset.state : '')) : '',
                    date: el.dataset.date || '',
                    url: el.dataset.url || '#',
                    directions: 'https://www.google.com/maps/dir/?api=1&destination=' + encodeURIComponent(el.dataset.lat + ',' + el.dataset.lng),
                    primary: true,
                }))
                .filter(p => isFinite(p.lat) && isFinite(p.lng));

            const points = catalogPins.length
                ? catalogPins
                    .map(p => ({
                        lat: parseFloat(p.lat),
                        lng: parseFloat(p.lng),
                        title: p.title || 'Event',
                        venue: p.venue || '',
                        date: p.date || '',
                        url: p.url || '#',
                        directions: p.directions || ('https://www.google.com/maps/dir/?api=1&destination=' + encodeURIComponent(p.lat + ',' + p.lng)),
                        primary: Boolean(p.featured) || pageIds.has(p.url),
                    }))
                    .filter(p => isFinite(p.lat) && isFinite(p.lng))
                : domPoints;

            if (!points.length) {
                mapEl.innerHTML = '<p style="padding:24px;color:var(--color-legacy-muted);font-size:.85rem;">None of these events have a verified location yet. List and grid views show everything.</p>';
                return;
            }
            mapLoading = true;
            // Leaflet is loaded lazily, only when someone asks for the map — the list never pays for it.
            const load = (href, isCss) => new Promise((resolve, reject) => {
                const el = document.createElement(isCss ? 'link' : 'script');
                if (isCss) { el.rel = 'stylesheet'; el.href = href; }
                else { el.src = href; el.async = true; el.defer = true; }
                el.onload = resolve; el.onerror = reject;
                document.head.appendChild(el);
            });
            Promise.all([
                load('https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css', true),
                load('https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js', false),
            ]).then(() => {
                mapEl.innerHTML = '';
                map = L.map(mapEl, { scrollWheelZoom: false }).setView([39.5, -98.35], 4);
                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    maxZoom: 19,
                    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
                }).addTo(map);

                const markerLayer = L.layerGroup().addTo(map);

                function renderPopup(p) {
                    const meta = [p.date, p.venue].filter(Boolean).map(escapeHtml).join(' · ');
                    return '<div class="eb-map-popup">'
                        + '<strong>' + escapeHtml(p.title) + '</strong>'
                        + (meta ? '<div class="eb-map-popup-meta">' + meta + '</div>' : '')
                        + '<div class="eb-map-popup-actions">'
                        + '<a href="' + escapeHtml(p.url) + '">View event</a>'
                        + ' · <a href="' + escapeHtml(p.directions) + '" target="_blank" rel="noopener">Directions ↗</a>'
                        + '</div></div>';
                }

                // Viewport-aware pixel clustering with Primary / Secondary marker hierarchy:
                // groups nearby pins at low zoom levels and expands cleanly when clicked or zoomed in.
                function renderClusters() {
                    markerLayer.clearLayers();
                    const zoom = map.getZoom();
                    const clusterRadiusPx = zoom >= 14 ? 0 : (zoom >= 10 ? 44 : 58);
                    const buckets = [];

                    points.forEach(p => {
                        const px = map.project([p.lat, p.lng], zoom);
                        let joined = null;
                        if (clusterRadiusPx > 0) {
                            for (const b of buckets) {
                                const dx = px.x - b.cx;
                                const dy = px.y - b.cy;
                                if ((dx * dx + dy * dy) <= clusterRadiusPx * clusterRadiusPx) {
                                    joined = b;
                                    break;
                                }
                            }
                        }
                        if (joined) {
                            const n = joined.items.length;
                            joined.cx = (joined.cx * n + px.x) / (n + 1);
                            joined.cy = (joined.cy * n + px.y) / (n + 1);
                            joined.lat = (joined.lat * n + p.lat) / (n + 1);
                            joined.lng = (joined.lng * n + p.lng) / (n + 1);
                            joined.primary = joined.primary || p.primary;
                            joined.items.push(p);
                        } else {
                            buckets.push({ cx: px.x, cy: px.y, lat: p.lat, lng: p.lng, primary: p.primary, items: [p] });
                        }
                    });

                    buckets.forEach(b => {
                        if (b.items.length === 1) {
                            const p = b.items[0];
                            const icon = L.divIcon({
                                className: 'eb-map-pin-wrap',
                                html: '<span class="eb-map-pin ' + (p.primary ? 'is-primary' : 'is-secondary') + '" aria-hidden="true"></span>',
                                iconSize: [28, 28],
                                iconAnchor: [14, 14],
                                popupAnchor: [0, -14],
                            });
                            const marker = L.marker([p.lat, p.lng], { icon, title: p.title, alt: p.title }).addTo(markerLayer);
                            marker.bindPopup(renderPopup(p));
                        } else {
                            const count = b.items.length;
                            const icon = L.divIcon({
                                className: 'eb-map-cluster-wrap',
                                html: '<button type="button" class="eb-map-cluster ' + (b.primary ? 'is-primary' : 'is-secondary') + '" aria-label="' + count + ' events in this area">' + count + '</button>',
                                iconSize: [38, 38],
                                iconAnchor: [19, 19],
                            });
                            const clusterMarker = L.marker([b.lat, b.lng], { icon, title: count + ' events in this area' }).addTo(markerLayer);
                            clusterMarker.on('click', () => {
                                const cBounds = b.items.map(item => [item.lat, item.lng]);
                                map.fitBounds(cBounds, { padding: [44, 44], maxZoom: Math.min(16, zoom + 3) });
                            });
                        }
                    });
                }

                const bounds = points.map(p => [p.lat, p.lng]);
                if (bounds.length === 1) {
                    map.setView(bounds[0], 14);
                } else if (bounds.length > 1) {
                    map.fitBounds(bounds, { padding: [36, 36], maxZoom: 14 });
                }

                renderClusters();
                map.on('zoomend', renderClusters);
                setTimeout(() => {
                    map.invalidateSize();
                    if (bounds.length === 1) {
                        map.setView(bounds[0], 14);
                    } else if (bounds.length > 1) {
                        map.fitBounds(bounds, { padding: [36, 36], maxZoom: 14 });
                    }
                    renderClusters();
                }, 60);
            }).catch(() => {
                mapEl.innerHTML = '<p style="padding:24px;color:var(--color-legacy-muted);font-size:.85rem;">The map could not be loaded. List and grid views show every event.</p>';
            }).finally(() => { mapLoading = false; });
        }

        buttons.forEach(btn => btn.addEventListener('click', () => applyView(btn.dataset.view)));

        const params = new URLSearchParams(window.location.search);
        const wanted = params.get('view') || (() => { try { return localStorage.getItem('eb-discovery-view'); } catch (e) { return null; } })();
        applyView(['grid', 'list', 'map'].includes(wanted) ? wanted : 'grid');
    })();

    function focusSearch() {
        const el = document.getElementById('events-search-input');
        if (el) {
            el.focus();
            el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    }
</script>
@endsection
