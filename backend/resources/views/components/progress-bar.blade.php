@props([
    'label',
    'value',
    'max' => 100,
    'variant' => 'default',
    'size' => 'md',
    'showValue' => true,
])

@php
    $percentage = min(100, max(0, ($value / $max) * 100));
    $variantClass = match($variant) {
        'success' => 'eb-progress-success',
        'warning' => 'eb-progress-warning',
        'error', 'danger' => 'eb-progress-error',
        'info' => 'eb-progress-info',
        default => 'eb-progress-default',
    };

    $sizeClass = match($size) {
        'sm' => 'eb-progress-sm',
        'lg' => 'eb-progress-lg',
        default => '',
    };
@endphp

<div {{ $attributes->merge(['class' => 'eb-progress ' . $variantClass . ' ' . $sizeClass]) }}>
    @if($label)
        <div class="eb-progress-header">
            <span class="eb-progress-label">{{ $label }}</span>
            @if($showValue)
                <span class="eb-progress-value">{{ $value }}/{{ $max }}</span>
            @endif
        </div>
    @endif
    <div class="eb-progress-track">
        <div class="eb-progress-fill" style="width: {{ $percentage }}%"></div>
    </div>
</div>
