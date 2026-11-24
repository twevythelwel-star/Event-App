@props([
    'variant' => 'default',
    'size' => 'md',
    'icon' => null,
])

@php
    $variantClass = match($variant) {
        'primary' => 'eb-btn-primary',
        'secondary' => 'eb-btn-secondary',
        'outline' => 'eb-btn-outline',
        'ghost' => 'eb-btn-ghost',
        'destructive', 'danger' => 'eb-btn-destructive',
        'success' => 'eb-btn-success',
        'warning' => 'eb-btn-warning',
        default => 'eb-btn-primary',
    };

    $sizeClass = match($size) {
        'sm' => 'eb-btn-sm',
        'lg' => 'eb-btn-lg',
        'xl' => 'eb-btn-xl',
        default => '',
    };
@endphp

<span {{ $attributes->merge(['class' => 'eb-btn ' . $variantClass . ' ' . $sizeClass]) }}>
    @if($icon)
        <x-icon :name="$icon" size="sm" />
    @endif
    <span>{{ $slot }}</span>
</span>
