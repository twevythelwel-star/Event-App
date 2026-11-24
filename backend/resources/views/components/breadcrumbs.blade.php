@props([
    'items' => [],
])

@php
    $crumbs = collect($items)->map(fn ($item) => [
        'name' => $item['name'] ?? $item['label'] ?? '',
        'url' => $item['url'] ?? $item['href'] ?? null,
    ])->values();
@endphp

<nav {{ $attributes->merge(['class' => 'eb-breadcrumbs', 'aria-label' => 'Breadcrumb']) }}>
    <ol class="eb-breadcrumbs-list">
        @foreach($crumbs as $index => $item)
            <li class="eb-breadcrumbs-item">
                @if($index > 0)
                    <span class="eb-breadcrumbs-separator" aria-hidden="true">/</span>
                @endif
                @if($item['url'] && $index < $crumbs->count() - 1)
                    <a href="{{ $item['url'] }}" class="eb-breadcrumbs-link">{{ $item['name'] }}</a>
                @else
                    <span class="eb-breadcrumbs-current" aria-current="page">{{ $item['name'] }}</span>
                @endif
            </li>
        @endforeach
    </ol>
</nav>
