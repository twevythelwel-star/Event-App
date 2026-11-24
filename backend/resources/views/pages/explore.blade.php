@extends('layouts.app')

@section('title', 'Explore Events — EventBite')
@section('page-title', 'Explore Events')

@section('meta-description', 'Explore event categories and discover events by type on EventBite.')

@push('canonical')
    <x-canonical :url="route('explore.index')" />
@endpush


{{--
    Unified discovery page (formerly mobile/explore.blade.php). One responsive view for every
    device: the grid collapses from four columns to two to one via the shared breakpoint system
    (see public/css/10-responsive.css and docs/responsive-design.md). No User-Agent detection.
--}}
@section('content')
<style>
    .eb-explore { display: flex; flex-direction: column; gap: var(--space-6, 1.5rem); }
    .eb-explore-hero {
        padding: var(--space-6, 1.5rem);
        border-radius: var(--radius-lg, 16px);
        background: var(--gradient-surface-3d, var(--color-surface));
        border: 1px solid var(--color-border, var(--color-border));
    }
    .eb-explore-hero h1 { margin: 0 0 var(--space-2, .5rem); }
    .eb-explore-hero p { margin: 0; color: var(--color-text-secondary, var(--color-text-secondary)); }

    /* Category grid: mobile-first — one column, two at 480px, four at 1024px. */
    .eb-explore-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(min(100%, 220px), 1fr));
        gap: var(--space-4, 1rem);
        margin: 0;
        padding: 0;
        list-style: none;
    }
    .eb-explore-card {
        position: relative;
        display: block;
        aspect-ratio: var(--ratio-square, 1 / 1);
        border-radius: var(--radius-lg, 16px);
        overflow: hidden;
        border: 1px solid var(--color-border, var(--color-border));
        background: var(--color-surface, var(--color-legacy-surface));
        text-decoration: none;
        color: inherit;
    }
    .eb-explore-card img,
    .eb-explore-card picture { width: 100%; height: 100%; display: block; }
    .eb-explore-card .category-card-image { width: 100%; height: 100%; object-fit: cover; transition: transform var(--duration-slow, 280ms) var(--ease-standard, ease); }
    .eb-explore-card:hover .category-card-image,
    .eb-explore-card:focus-visible .category-card-image { transform: scale(1.05); }
    .eb-explore-card-overlay {
        position: absolute;
        inset: 0;
        background: linear-gradient(180deg, rgba(7, 17, 31, 0.15) 0%, rgba(7, 17, 31, 0.78) 100%);
        display: flex;
        flex-direction: column;
        justify-content: flex-end;
        gap: var(--space-1, .25rem);
        padding: var(--space-4, 1rem);
    }
    .eb-explore-card-icon { font-size: 1.5rem; line-height: 1; }
    .eb-explore-card-name {
        font-family: var(--font-display);
        font-size: var(--text-card-size, 1.0625rem);
        font-weight: 700;
        color: var(--color-text-primary, var(--color-text-primary));
        margin: 0;
        line-height: 1.25;
    }
    @media (min-width: 1024px) {
        .eb-explore-grid { grid-template-columns: repeat(4, minmax(0, 1fr)); }
    }
    @media (min-width: 640px) and (max-width: 1023px) {
        .eb-explore-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    }
</style>

<div class="eb-explore">
    <section class="eb-explore-hero" aria-labelledby="explore-heading">
        <h1 id="explore-heading" class="eb-text-page-title">Explore Events</h1>
        <p>Browse events by kind — music, food, culture, family and more.</p>
    </section>

    <ul class="eb-explore-grid">
        @foreach($categories as $category)
            <li>
                <a href="{{ route('events.index', ['kind' => strtolower(str_replace(' ', '-', $category['name']))]) }}" class="eb-explore-card">
                    <x-responsive-image :image="$category['image']" sizes="(min-width: 1024px) 300px, (min-width: 640px) 30vw, 90vw" alt="{{ $category['name'] }}" class="category-card-image" />
                    <span class="eb-explore-card-overlay">
                        <span class="eb-explore-card-icon" aria-hidden="true">{{ $category['icon'] }}</span>
                        <span class="eb-explore-card-name">{{ $category['name'] }}</span>
                    </span>
                </a>
            </li>
        @endforeach
    </ul>
</div>
@endsection
