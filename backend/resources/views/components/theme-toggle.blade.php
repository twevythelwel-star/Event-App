@props([
    // 'segmented' renders the full System / Light / Dark control.
    // 'icon' renders a compact header button that flips between light and dark.
    'variant' => 'segmented',
    'label' => 'Theme',
])

@if($variant === 'icon')
    <button
        type="button"
        class="eb-theme-toggle eb-theme-toggle-icon"
        data-theme-toggle
        data-theme-set="toggle"
        aria-label="Toggle color theme"
        title="Toggle light / dark theme"
    >
        <span class="eb-theme-icon-sun" data-theme-icon-for="light" aria-hidden="true">
            <x-icon name="sun" size="sm" />
        </span>
        <span class="eb-theme-icon-moon" data-theme-icon-for="dark" aria-hidden="true">
            <x-icon name="moon" size="sm" />
        </span>
    </button>
@else
    <div
        class="eb-theme-toggle"
        data-theme-toggle
        role="radiogroup"
        aria-label="{{ $label }}"
    >
        <button
            type="button"
            class="eb-theme-toggle-option"
            data-theme-option="system"
            data-theme-set="system"
            role="radio"
            aria-checked="true"
        >
            <x-icon name="monitor" size="sm" />
            <span>System</span>
        </button>
        <button
            type="button"
            class="eb-theme-toggle-option"
            data-theme-option="light"
            data-theme-set="light"
            role="radio"
            aria-checked="false"
        >
            <x-icon name="sun" size="sm" />
            <span>Light</span>
        </button>
        <button
            type="button"
            class="eb-theme-toggle-option"
            data-theme-option="dark"
            data-theme-set="dark"
            role="radio"
            aria-checked="false"
        >
            <x-icon name="moon" size="sm" />
            <span>Dark</span>
        </button>
    </div>
@endif
