@props([
    'variant' => 'default',
    'size' => 'md',
    'icon' => null,
    'dot' => false,
])

@php
    $variantClass = match($variant) {
        'success' => 'eb-badge-success',
        'warning' => 'eb-badge-warning',
        'error', 'danger' => 'eb-badge-error',
        'info' => 'eb-badge-info',
        'purple' => 'eb-badge-purple',
        'primary' => 'eb-badge-primary',
        'secondary' => 'eb-badge-secondary',
        default => 'eb-badge-default',
    };

    $sizeClass = match($size) {
        'sm' => 'eb-badge-sm',
        'lg' => 'eb-badge-lg',
        default => '',
    };

    $classes = trim(implode(' ', array_filter([
        'eb-badge',
        $variantClass,
        $sizeClass,
    ])));
@endphp

<span {{ $attributes->merge(['class' => $classes]) }}>
    @if($dot)
        <span class="eb-badge-dot" aria-hidden="true"></span>
    @endif
    @if($icon)
        <x-icon :name="$icon" size="sm" />
    @endif
    <span>{{ $slot }}</span>
</span>
