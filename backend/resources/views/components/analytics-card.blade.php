@props([
    'title',
    'variant' => 'default',
    'icon' => 'chart',
    'description' => null,
])

@php
    $variantClass = match($variant) {
        'primary' => 'eb-analytics-primary',
        'success' => 'eb-analytics-success',
        'warning' => 'eb-analytics-warning',
        'error' => 'eb-analytics-error',
        'info' => 'eb-analytics-info',
        default => 'eb-analytics-default',
    };
@endphp

<div {{ $attributes->merge(['class' => 'eb-analytics-card ' . $variantClass]) }}>
    <div class="eb-analytics-header">
        <div class="eb-analytics-icon">
            <x-icon :name="$icon" size="lg" />
        </div>
        <div class="eb-analytics-title-group">
            <h3 class="eb-analytics-title">{{ $title }}</h3>
            @if($description)
                <p class="eb-analytics-description">{{ $description }}</p>
            @endif
        </div>
    </div>
    <div class="eb-analytics-content">
        {{ $slot }}
    </div>
</div>
