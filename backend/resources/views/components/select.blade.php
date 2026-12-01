@props([
    'label',
    'id' => null,
    'options' => [],
    'selected' => null,
    'placeholder' => 'Select an option',
    'name' => 'select',
    'required' => false,
    'disabled' => false,
])

@php
    $selectId = $id ?: 'eb-select-' . \Illuminate\Support\Str::slug($name);
@endphp

<div {{ $attributes->merge(['class' => 'eb-select-custom']) }}>
    @if($label)
        <label for="{{ $selectId }}" class="eb-select-label">{{ $label }}</label>
    @endif
    <div class="eb-select-wrapper">
        <select 
            id="{{ $selectId }}"
            name="{{ $name }}" 
            class="eb-select-input"
            {{ $required ? 'required' : '' }}
            {{ $disabled ? 'disabled' : '' }}
        >
            <option value="">{{ $placeholder }}</option>
            @foreach($options as $option)
                <option value="{{ $option['value'] }}" {{ $selected === $option['value'] ? 'selected' : '' }}>
                    {{ $option['label'] }}
                </option>
            @endforeach
        </select>
        <div class="eb-select-icon" aria-hidden="true">
            <x-icon name="chevron-down" size="sm" />
        </div>
    </div>
</div>
