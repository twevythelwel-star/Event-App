@props([
    'items' => [],
    'current' => null,
    'variant' => 'default',
])

@php
    $variantClass = match($variant) {
        'pills' => 'eb-nav-pills',
        'tabs' => 'eb-nav-tabs',
        'vertical' => 'eb-nav-vertical',
        default => 'eb-nav-default',
    };
@endphp

<nav {{ $attributes->merge(['class' => 'eb-navigation ' . $variantClass]) }}>
    <ul class="eb-nav-list">
        @foreach($items as $item)
            @php
                $isActive = $current === $item['key'] || (!$current && $loop->first);
            @endphp
            <li class="eb-nav-item">
                <a 
                    href="{{ $item['href'] }}" 
                    class="eb-nav-link {{ $isActive ? 'eb-nav-link-active' : '' }}"
                    @if($isActive) aria-current="page" @endif
                >
                    @if(isset($item['icon']))
                        <x-icon :name="$item['icon']" size="sm" />
                    @endif
                    <span>{{ $item['label'] }}</span>
                    @if(isset($item['badge']))
                        <x-badge variant="info" size="sm">{{ $item['badge'] }}</x-badge>
                    @endif
                </a>
            </li>
        @endforeach
    </ul>
</nav>
