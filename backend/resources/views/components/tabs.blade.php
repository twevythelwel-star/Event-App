@props([
    'variant' => 'default',
    'items' => [],
    'active' => null,
])

@php
    $variantClass = match($variant) {
        'pills' => 'eb-tabs-pills',
        'underline' => 'eb-tabs-underline',
        'boxed' => 'eb-tabs-boxed',
        default => 'eb-tabs-default',
    };
@endphp

<div {{ $attributes->merge(['class' => 'eb-tabs ' . $variantClass]) }} role="tablist">
    @foreach($items as $item)
        @php
            $isActive = $active === $item['key'] || (!$active && $loop->first);
        @endphp
        <button
            type="button"
            role="tab"
            aria-selected="{{ $isActive ? 'true' : 'false' }}"
            aria-controls="{{ $item['key'] }}-panel"
            class="eb-tab {{ $isActive ? 'eb-tab-active' : '' }}"
            data-tab="{{ $item['key'] }}"
        >
            @if(isset($item['icon']))
                <x-icon :name="$item['icon']" size="sm" />
            @endif
            <span>{{ $item['label'] }}</span>
            @if(isset($item['count']))
                <span class="eb-tab-count">{{ $item['count'] }}</span>
            @endif
        </button>
    @endforeach
</div>
