{{--
    Says what a picture is when it is not the record's own image: "Illustrative photo" on a library photograph shown
    for an event with no flyer. Place it inside the image's positioned container. Renders nothing otherwise.

    Props: image  App\Support\ResponsiveImage
           corner 'bottom-left' (default), 'top-left' or 'top-right'
--}}
@props(['image', 'corner' => 'bottom-left'])
@if($image->label)
    <span class="eb-image-label iu-position-absolute iu-z-index-3 iu-padding-3px-9px iu-border-radius-999px iu-background-rgba-7-17-31-8 iu-color-var-color-text-primary iu-font-size-11px iu-font-weight-600 iu-letter-spacing-01em iu-pointer-events-none" title="{{ $image->alt }}"
          style="{{ $corner === 'top-right' ? 'right: 10px' : 'left: 10px' }}; {{ $corner === 'bottom-left' ? 'bottom: 10px' : 'top: 10px' }}">
        {{ $image->label }}
    </span>
@endif
