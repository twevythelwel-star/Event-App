{{--
    Centralized EventBite brand component. All logo rendering in the app should go through this
    component — do not hardcode logo paths in views.

    Variants:
      primary   full wordmark lockup, 180 px wide            (default; "wordmark" is an alias)
      compact   full wordmark lockup, 144 px wide (sidebars, footers)
      icon      square brand mark, 40 px                      (auth, nav, app chrome)
      mobile    square brand mark, 44 px                      (mobile navigation)
      loading   square brand mark, 64 px, for splash/preloader states
      email     full lockup as PNG with an absolute URL       (mail clients may not show WebP)

    The square mark derivatives live in images/branding/logos/ (source of truth:
    eventbite-logo-source-2048.jpg). The wordmark lockup derivatives live in
    images/brand/ — no dedicated light/dark artwork exists yet, so `theme` adds
    semantic classes only; both backgrounds render the same approved asset.

    Props:
      variant   logo variation (see above)
      theme     auto | light | dark — semantic surface hint for CSS hooks
      link      true to wrap the logo in a link to the homepage
      href      custom link target when `link` is true
      width     override display width in px
      height    override display height in px
      alt       accessible description (defaults to "EventBite")
      loading   eager | lazy (defaults to lazy; use eager for above-the-fold logos)
--}}
@props([
    'variant' => 'primary',
    'theme' => 'auto',
    'link' => false,
    'href' => '/',
    'width' => null,
    'height' => null,
    'alt' => 'EventBite',
    'loading' => 'lazy',
])
@php
    $variant = $variant === 'wordmark' ? 'primary' : $variant;

    // [src, intrinsic width, intrinsic height, 2x src]
    [$src, $w, $h, $src2x] = match ($variant) {
        'compact' => ['images/brand/eventbite-logo-360.webp', 144, 49, 'images/brand/eventbite-logo-600.webp'],
        'icon' => ['images/branding/logos/eventbite-logo-mark-128.png', 40, 40, 'images/branding/logos/eventbite-logo-mark-256.png'],
        'mobile' => ['images/branding/logos/eventbite-logo-mark-128.webp', 44, 44, 'images/branding/logos/eventbite-logo-mark-256.webp'],
        'loading' => ['images/branding/logos/eventbite-logo-mark-256.png', 64, 64, 'images/branding/logos/eventbite-logo-mark-512.png'],
        'email' => ['images/brand/eventbite-logo-600.png', 220, 75, null],
        default => ['images/brand/eventbite-logo-360.webp', 180, 61, 'images/brand/eventbite-logo-600.webp'],
    };

    $width = $width ?? $w;
    $height = $height ?? $h;
    $theme = in_array($theme, ['light', 'dark'], true) ? $theme : 'auto';
@endphp
@if($link)<a href="{{ $href }}" class="brand-logo-link" aria-label="{{ $alt }}">@endif
<img
    {{ $attributes->merge(['class' => 'brand-logo brand-logo--' . $variant . ' brand-logo--on-' . $theme]) }}
    src="{{ asset($src) }}"
    @if($src2x) srcset="{{ asset($src) }} 1x, {{ asset($src2x) }} 2x" @endif
    alt="{{ $alt }}"
    width="{{ $width }}"
    height="{{ $height }}"
    loading="{{ $loading }}"
    decoding="async"
>
@if($link)</a>@endif
