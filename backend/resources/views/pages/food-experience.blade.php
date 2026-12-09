@extends('layouts.app')

@section('title', 'Food & Experience — EventBite')
@section('page-title', 'Food & Experience')

@section('meta-description', 'Discover food festivals, culinary events, and food experiences on EventBite.')

@push('canonical')
    <x-canonical :url="route('food.experience')" />
@endpush


{{--
    Unified food & experience page (formerly mobile/food-experience.blade.php). One responsive view
    for every device: the hero uses the banner ratio token and the photo grid is fluid
    (see public/css/10-responsive.css and docs/responsive-design.md). No User-Agent detection.
--}}
@section('content')
<style>
    .eb-food { display: flex; flex-direction: column; gap: var(--space-6, 1.5rem); }

    .eb-food-hero {
        position: relative;
        width: 100%;
        aspect-ratio: var(--ratio-banner, 21 / 9);
        max-height: 420px;
        border-radius: var(--radius-lg, 16px);
        overflow: hidden;
        border: 1px solid var(--color-border, var(--color-border));
    }
    .eb-food-hero img,
    .eb-food-hero picture { position: absolute; inset: 0; width: 100%; height: 100%; }
    .eb-food-hero-overlay {
        position: absolute;
        inset: 0;
        background: linear-gradient(180deg, rgba(7, 17, 31, 0.25) 0%, rgba(7, 17, 31, 0.72) 55%, rgba(7, 17, 31, 0.95) 100%);
    }
    .eb-food-hero-content {
        position: absolute;
        inset: auto 0 0 0;
        padding: clamp(1rem, 4vw, 1.75rem);
        color: var(--color-text-primary, var(--color-text-primary));
    }
    .eb-food-hero-title {
        font-family: var(--font-display);
        font-size: var(--text-display-size, clamp(1.875rem, 3.5vw, 2.75rem));
        font-weight: 800;
        line-height: 1.15;
        margin: 0 0 var(--space-2, .5rem);
        letter-spacing: -0.02em;
    }
    .eb-food-hero-subtitle { font-size: var(--text-body-size, .9375rem); color: var(--color-text-secondary, var(--color-text-secondary)); margin: 0; }

    /* Photo grid: two columns on phones, four on desktop — fluid via auto-fill. */
    .food-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(min(100%, 180px), 1fr));
        gap: var(--space-3, .75rem);
        margin: 0;
        padding: 0;
        list-style: none;
    }
    .eb-food-item { aspect-ratio: var(--ratio-square, 1 / 1); border-radius: var(--radius-md, 12px); overflow: hidden; border: 1px solid var(--color-border, var(--color-border)); background: var(--color-surface, var(--color-legacy-surface)); }
    .eb-food-item img, .eb-food-item picture { width: 100%; height: 100%; display: block; object-fit: cover; }
    @media (min-width: 640px) { .food-grid { grid-template-columns: repeat(4, minmax(0, 1fr)); } }

    .eb-food-featured { display: flex; flex-direction: column; gap: var(--space-3, .75rem); }
    .eb-food-featured-card {
        display: block;
        border-radius: var(--radius-lg, 16px);
        overflow: hidden;
        background: var(--color-surface, var(--color-legacy-surface));
        border: 1px solid var(--color-border, var(--color-border));
        text-decoration: none;
        color: inherit;
    }
    .eb-food-featured-card img, .eb-food-featured-card picture { width: 100%; height: 100%; aspect-ratio: var(--ratio-event, 16 / 10); object-fit: cover; display: block; }
    .eb-food-featured-content { padding: var(--space-4, 1rem); display: flex; flex-direction: column; gap: var(--space-2, .5rem); }
    .eb-food-featured-title { font-family: var(--font-display); font-size: var(--text-card-size, 1.0625rem); font-weight: 700; color: var(--color-text-primary, var(--color-text-primary)); margin: 0; }
    .eb-food-featured-meta { display: flex; align-items: center; gap: var(--space-2, .5rem); font-size: var(--text-supporting-size, .84375rem); color: var(--color-text-secondary, var(--color-text-secondary)); flex-wrap: wrap; }
</style>

<div class="eb-food">
    <section class="eb-food-hero" aria-labelledby="food-heading">
        @push('head')
            <x-preload-image :image="$heroImage" sizes="(min-width: 1024px) 1200px, 100vw" />
        @endpush
        <x-responsive-image :image="$heroImage" sizes="(min-width: 1024px) 1200px, 100vw" eager alt="Food festival and culinary experiences" />
        <div class="eb-food-hero-overlay" aria-hidden="true"></div>
        <div class="eb-food-hero-content">
            <h1 id="food-heading" class="eb-food-hero-title">Good food. Great company.</h1>
            <p class="eb-food-hero-subtitle">Savor the flavours. Share the moments.</p>
        </div>
    </section>

    @if($foodImages->isNotEmpty())
        <ul class="food-grid" aria-label="Food and culinary photography">
            @foreach($foodImages as $foodImage)
                <li class="eb-food-item">
                    <x-responsive-image :image="$foodImage" sizes="(min-width: 640px) 280px, 45vw" fit="cover" />
                </li>
            @endforeach
        </ul>
    @endif

    @if($events->isNotEmpty())
        @php $featuredEvent = $events->first(); @endphp
        <section class="eb-food-featured" aria-labelledby="food-featured-heading">
            <h2 id="food-featured-heading" class="eb-text-section-title eb-m-0">Featured food event</h2>
            <a href="{{ route('events.show', $featuredEvent->id) }}" class="eb-food-featured-card">
                <x-responsive-image :image="$featuredEvent->coverImage()" sizes="(min-width: 1024px) 1200px, 100vw" alt="{{ $featuredEvent->title }}" />
                <span class="eb-food-featured-content">
                    <span class="eb-food-featured-title">{{ $featuredEvent->title }}</span>
                    <span class="eb-food-featured-meta">
                        <x-icon name="calendar" size="sm" />
                        <span>{{ $featuredEvent->date_str ?? 'Date TBA' }}{{ $featuredEvent->time_str ? ' · ' . $featuredEvent->time_str : '' }}</span>
                    </span>
                    <span class="eb-food-featured-meta">
                        <x-icon name="map-pin" size="sm" />
                        <span>{{ $featuredEvent->venue_name ?? 'Venue TBA' }}{{ $featuredEvent->city ? ', ' . $featuredEvent->city : '' }}</span>
                    </span>
                </span>
            </a>
        </section>
    @endif
</div>
@endsection
