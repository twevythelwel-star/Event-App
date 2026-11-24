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

    $initials = $name ? strtoupper(substr($name, 0, 2)) : '?';
@endphp

<div {{ $attributes->merge(['class' => 'eb-avatar ' . $sizeClass]) }}>
    @if($src)
        <img src="{{ $src }}" alt="{{ $alt }}" class="eb-avatar-img" loading="lazy" decoding="async">
    @else
        <span class="eb-avatar-initials">{{ $initials }}</span>
    @endif
    @if($status)
        <span class="eb-avatar-status eb-avatar-status-{{ $status }}" aria-hidden="true"></span>
    @endif
</div>
