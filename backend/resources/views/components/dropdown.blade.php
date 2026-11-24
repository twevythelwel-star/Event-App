@props([
    'title',
    'items' => [],
    'current' => null,
])

<div {{ $attributes->merge(['class' => 'eb-dropdown']) }}>
    <button type="button" class="eb-dropdown-trigger">
        <span>{{ $title }}</span>
        <x-icon name="chevron-down" size="sm" />
    </button>
    <div class="eb-dropdown-menu" role="menu">
        @foreach($items as $item)
            @if(isset($item['divider']))
                <div class="eb-dropdown-divider" role="separator"></div>
            @else
                <a 
                    href="{{ $item['href'] ?? '#' }}" 
                    class="eb-dropdown-item {{ $current === $item['key'] ? 'eb-dropdown-item-active' : '' }}"
                    role="menuitem"
                >
                    @if(isset($item['icon']))
                        <x-icon :name="$item['icon']" size="sm" />
                    @endif
                    <span>{{ $item['label'] }}</span>
                    @if(isset($item['badge']))
                        <x-badge variant="info" size="sm">{{ $item['badge'] }}</x-badge>
                    @endif
                </a>
            @endif
        @endforeach
    </div>
</div>
