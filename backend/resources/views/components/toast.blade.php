@props([
    'message' => 'Operation completed successfully',
    'variant' => 'success',
    'duration' => 5000,
    'position' => 'top-right',
])

@php
    $variantClass = match($variant) {
        'success' => 'eb-toast-success',
        'warning' => 'eb-toast-warning',
        'error', 'danger' => 'eb-toast-error',
        'info' => 'eb-toast-info',
        default => 'eb-toast-success',
    };

    $positionClass = match($position) {
        'top-left' => 'eb-toast-top-left',
        'top-center' => 'eb-toast-top-center',
        'top-right' => 'eb-toast-top-right',
        'bottom-left' => 'eb-toast-bottom-left',
        'bottom-center' => 'eb-toast-bottom-center',
        'bottom-right' => 'eb-toast-bottom-right',
        default => 'eb-toast-top-right',
    };

    $iconName = match($variant) {
        'success' => 'check-circle',
        'warning' => 'alert-triangle',
        'error', 'danger' => 'x-circle',
        'info' => 'info',
        default => 'check-circle',
    };
@endphp

<div {{ $attributes->merge(['class' => 'eb-toast ' . $variantClass . ' ' . $positionClass, 'role' => 'alert']) }}>
    <div class="eb-toast-icon">
        <x-icon :name="$iconName" size="md" />
    </div>
    <div class="eb-toast-content">
        <div class="eb-toast-message">{{ $message }}</div>
    </div>
    <button type="button" class="eb-toast-close" aria-label="Dismiss notification">
        <x-icon name="x" size="sm" />
    </button>
</div>
