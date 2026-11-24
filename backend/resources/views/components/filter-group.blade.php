@props([
    'label',
    'options' => [],
    'selected' => null,
    'name' => 'filter',
    'multiple' => false,
])

<div {{ $attributes->merge(['class' => 'eb-filter-group']) }}>
    @if($label)
        <label class="eb-filter-label">{{ $label }}</label>
    @endif
    <div class="eb-filter-options">
        @foreach($options as $option)
            @php
                $isSelected = is_array($selected) ? in_array($option['value'], $selected) : $selected === $option['value'];
            @endphp
            <label class="eb-filter-option {{ $isSelected ? 'eb-filter-option-selected' : '' }}">
                <input
                    type="{{ $multiple ? 'checkbox' : 'radio' }}"
                    name="{{ $name }}{{ $multiple ? '[]' : '' }}"
                    value="{{ $option['value'] }}"
                    {{ $isSelected ? 'checked' : '' }}
                    class="eb-filter-input"
                >
                <span class="eb-filter-option-label">{{ $option['label'] }}</span>
                @if(isset($option['count']))
                    <span class="eb-filter-option-count">{{ $option['count'] }}</span>
                @endif
            </label>
        @endforeach
    </div>
</div>
