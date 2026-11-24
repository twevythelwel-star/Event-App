@props([
    'title',
    'description' => null,
    'icon' => 'alert-circle',
    'action' => null,
    'actionLabel' => null,
    'actionHref' => null,
    'variant' => 'error',
])

@php
    $variantClass = match($variant) {
        'error' => 'eb-error-state-error',
        'warning' => 'eb-error-state-warning',
        'info' => 'eb-error-state-info',
        default => 'eb-error-state-error',
    };
@endphp

<div {{ $attributes->merge(['class' => 'eb-error-state ' . $variantClass]) }}>
    <div class="eb-error-state-icon">
        <x-icon :name="$icon" size="xl" />
    </div>
    <h3 class="eb-error-state-title">{{ $title }}</h3>
    @if($description)
        <p class="eb-error-state-description">{{ $description }}</p>
    @endif
    @if($action || $actionHref)
        <div class="eb-error-state-action">
            @if($actionHref)
                <x-button :href="$actionHref" variant="primary">
                    {{ $actionLabel ?? 'Try Again' }}
                </x-button>
            @elseif($action)
                {{ $action }}
            @endif
        </div>
    @endif
</div>
