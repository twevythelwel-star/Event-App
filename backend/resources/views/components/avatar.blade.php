@props([
    'name' => null,
    'src' => null,
    'alt' => '',
    'size' => 'md',
    'status' => null,
])

@php
    $sizeClass = match($size) {
        'sm' => 'eb-avatar-sm',
        'lg' => 'eb-avatar-lg',
        'xl' => 'eb-avatar-xl',
        default => '',
    };

    $pixelSize = match($size) {
        'sm' => 32,
        'lg' => 56,
        'xl' => 80,
        default => 40,
    };

    $initials = $name ? strtoupper(substr($name, 0, 2)) : '?';
@endphp

<div {{ $attributes->merge(['class' => 'eb-avatar ' . $sizeClass]) }}>
    @if($src)
        <img src="{{ $src }}" alt="{{ $alt }}" class="eb-avatar-img" width="{{ $pixelSize }}" height="{{ $pixelSize }}" loading="lazy" decoding="async">
    @else
        <span class="eb-avatar-initials">{{ $initials }}</span>
    @endif
    @if($status)
        <span class="eb-avatar-status eb-avatar-status-{{ $status }}" aria-hidden="true"></span>
    @endif
</div>
