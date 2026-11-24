@props([
    'options' => [],
    'name' => 'checkbox',
    'label' => null,
    'orientation' => 'vertical', // vertical or horizontal
    'required' => false,
])

@php
    $orientationClass = $orientation === 'horizontal' ? 'eb-checkbox-group-horizontal' : 'eb-checkbox-group-vertical';
@endphp

<div {{ $attributes->merge(['class' => 'eb-checkbox-group ' . $orientationClass]) }} @if($label) aria-label="{{ $label }}" @endif>
    @if($label)
        <div class="eb-checkbox-group-label">{{ $label }}</div>
    @endif
    @foreach($options as $option)
        <label class="eb-checkbox-option">
            <input 
                type="checkbox" 
                name="{{ $name }}[]" 
                value="{{ $option['value'] }}"
                class="eb-checkbox-input"
                {{ $required ? 'required' : '' }}
            >
            <span class="eb-checkbox-custom"></span>
            <span class="eb-checkbox-label">{{ $option['label'] }}</span>
            @if(isset($option['description']))
                <span class="eb-checkbox-description">{{ $option['description'] }}</span>
            @endif
        </label>
    @endforeach
</div>
