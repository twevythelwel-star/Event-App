@props([
    'title',
    'description' => null,
    'image' => null,
    'imageAlt' => '',
    'badge' => null,
    'badgeVariant' => 'default',
    'href' => null,
    'actions' => null,
])

<div {{ $attributes->merge(['class' => 'eb-card-featured']) }}>
    @if($image)
        <div class="eb-card-featured-media">
            <img src="{{ $image }}" alt="{{ $imageAlt }}" width="640" height="360" loading="lazy" decoding="async">
            @if($badge)
                <x-badge :variant="$badgeVariant" class="eb-card-featured-badge">{{ $badge }}</x-badge>
            @endif
        </div>
    @endif
    <div class="eb-card-featured-content">
        <h3 class="eb-card-featured-title">{{ $title }}</h3>
        @if($description)
            <p class="eb-card-featured-description">{{ $description }}</p>
        @endif
        @if($actions || $href)
            <div class="eb-card-featured-actions">
                @if($actions)
                    {{ $actions }}
                @endif
                @if($href)
                    <x-button :href="$href" variant="primary" size="sm">
                        Learn More
                    </x-button>
                @endif
            </div>
        @endif
    </div>
</div>
