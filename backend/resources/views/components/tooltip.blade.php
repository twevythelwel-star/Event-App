{{--
    CSS-only tooltip. The trigger is a focusable span so keyboard and screen-reader
    users get the same text via aria-label; sighted users see it on hover/focus.

    Usage: <x-tooltip text="Explains what this field does">?</x-tooltip>
    Put it right after a label or help text. `text` is also the aria-label.
--}}
@props([
    'text',
    'label' => 'Help',
])

<span class="eb-tooltip" tabindex="0" role="note" aria-label="{{ $label }}: {{ $text }}" data-tooltip="{{ $text }}">?</span>
