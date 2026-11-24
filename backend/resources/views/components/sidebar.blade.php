@props([
    'items' => [],
    'current' => null,
])

<div {{ $attributes->merge(['class' => 'eb-sidebar']) }}>
    <div class="eb-sidebar-header">
        {{ $header ?? '' }}
    </div>
    <nav class="eb-sidebar-nav">
        <ul class="eb-sidebar-list">
            @foreach($items as $item)
                @php
                    $isActive = $current === $item['key'] || (!$current && $loop->first);
                @endphp
                <li class="eb-sidebar-item">
                    <a 
                        href="{{ $item['href'] }}" 
                        class="eb-sidebar-link {{ $isActive ? 'eb-sidebar-link-active' : '' }}"
                        @if($isActive) aria-current="page" @endif
                    >
                        @if(isset($item['icon']))
                            <x-icon :name="$item['icon']" size="md" />
                        @endif
                        <span class="eb-sidebar-label">{{ $item['label'] }}</span>
                        @if(isset($item['badge']))
                            <x-badge variant="info" size="sm">{{ $item['badge'] }}</x-badge>
                        @endif
                    </a>
                </li>
            @endforeach
        </ul>
    </nav>
    @if(isset($footer))
        <div class="eb-sidebar-footer">{{ $footer }}</div>
    @endif
</div>
