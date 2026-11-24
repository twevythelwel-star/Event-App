@props([
    'name',
    'label',
    'placeholder' => 'Search...',
    'value' => '',
    'size' => 'md',
    'debounce' => 300,
])

@php
    $sizeClass = match($size) {
        'sm' => 'eb-search-sm',
        'lg' => 'eb-search-lg',
        default => '',
    };
@endphp

<div {{ $attributes->merge(['class' => 'eb-search ' . $sizeClass]) }}>
    <div class="eb-search-input-wrapper">
        <span class="eb-search-icon">
            <x-icon name="search" size="md" />
        </span>
        <input
            type="search"
            name="{{ $name }}"
            value="{{ old($name, $value) }}"
            placeholder="{{ $placeholder }}"
            class="eb-search-input"
            data-debounce="{{ $debounce }}"
        >
        @if($value)
            <button type="button" class="eb-search-clear" aria-label="Clear search">
                <x-icon name="x" size="sm" />
            </button>
        @endif
    </div>
    @if(isset($suggestions))
        <div class="eb-search-suggestions" role="listbox">
            {{ $suggestions }}
        </div>
    @endif
</div>
