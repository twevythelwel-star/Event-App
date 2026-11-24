@props([
    'options' => [],
    'name' => 'radio',
    'label' => null,
    'orientation' => 'vertical', // vertical or horizontal
    'required' => false,
])

@php
    $orientationClass = $orientation === 'horizontal' ? 'eb-radio-group-horizontal' : 'eb-radio-group-vertical';
@endphp

<div {{ $attributes->merge(['class' => 'eb-radio-group ' . $orientationClass]) }} role="radiogroup" @if($label) aria-label="{{ $label }}" @endif>
    @if($label)
        <div class="eb-radio-group-label">{{ $label }}</div>
    @endif
    @foreach($options as $option)
        <label class="eb-radio-option">
            <input 
                type="radio" 
                name="{{ $name }}" 
                value="{{ $option['value'] }}"
                class="eb-radio-input"
                {{ $required ? 'required' : '' }}
            >
            <span class="eb-radio-custom"></span>
            <span class="eb-radio-label">{{ $option['label'] }}</span>
            @if(isset($option['description']))
                <span class="eb-radio-description">{{ $option['description'] }}</span>
            @endif
        </label>
    @endforeach
</div>
