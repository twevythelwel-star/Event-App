{{--
    Loading indicator with a text label (announced politely to screen readers).
    Props: label, block (centered in its own area instead of inline),
           logo (show the EventBite loading mark above the spinner).
--}}
@props([
    'label' => 'Loading…',
    'block' => false,
    'logo' => false,
])

<div {{ $attributes->merge(['class' => $block ? 'eb-loading-block' : '']) }} role="status" aria-live="polite">
    @if($logo)
        <x-brand-logo class="iu-margin-bottom-0-5rem" variant="loading" alt="" />
    @endif
    <span class="eb-loading"><span class="eb-spinner" aria-hidden="true"></span><span>{{ $label }}</span></span>
</div>
