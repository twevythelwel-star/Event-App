@props([
    'variant' => 'panel',
    'title' => null,
    'subtitle' => null,
    'elevated' => false,
    'padding' => 'md',
    'hoverable' => false,
])

@php
    $variantClass = match($variant) {
        'event' => 'eb-event-card',
        'food' => 'eb-food-card',
        'ticket' => 'eb-ticket-card',
        'order' => 'eb-order-card',
        'payment' => 'eb-payment-card',
        'metric' => 'eb-metric-card',
        'featured' => 'eb-card-featured',
        default => 'eb-panel card' . ($elevated ? ' eb-panel-elevated' : ''),
    };

    $paddingClass = match($padding) {
        'sm' => 'eb-card-padding-sm',
        'lg' => 'eb-card-padding-lg',
        default => '',
    };

    $classes = trim(implode(' ', array_filter([
        $variantClass,
        $paddingClass,
        $hoverable ? 'eb-card-hoverable' : '',
    ])));
@endphp

<div {{ $attributes->merge(['class' => $classes]) }}>
    @if($title || isset($headerActions))
        <div class="eb-card-header card-header">
            <div>
                @if($title)
                    <h3 class="eb-card-title card-title">{{ $title }}</h3>
                @endif
                @if($subtitle)
                    <p class="eb-card-subtitle card-subtitle">{{ $subtitle }}</p>
                @endif
            </div>
            @if(isset($headerActions))
                <div class="eb-cluster">
                    {{ $headerActions }}
                </div>
            @endif
        </div>
    @endif

    {{ $slot }}

    @if(isset($footer))
        <div class="eb-card-footer">{{ $footer }}</div>
    @endif
</div>
