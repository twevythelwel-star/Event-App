<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $event->title }} — EventBite</title>
<style>
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background: transparent; }
    .ebw { display: block; text-decoration: none; color: inherit; border-radius: 12px; overflow: hidden;
           border: 1px solid rgba(128,128,128,.25); background: #111827; color: #f9fafb; }
    .ebw--light { background: #ffffff; color: #111827; }
    .ebw--brand { background: linear-gradient(135deg,#4c1d95,#7c3aed); color: #fff; }
    .ebw__media { position: relative; height: 140px; background-size: cover; background-position: center;
                  background-color: rgba(127,127,127,.2); }
    .ebw__body { padding: 12px 14px; }
    .ebw__title { font-size: 16px; font-weight: 800; line-height: 1.25; margin-bottom: 4px; }
    .ebw__meta { font-size: 12px; opacity: .8; margin-bottom: 8px; }
    .ebw__cta { display: inline-block; margin-top: 8px; padding: 7px 14px; border-radius: 999px;
                background: var(--ebw-accent, #7c3aed); color: #fff; font-size: 12px; font-weight: 700; }
    .ebw--button { display: inline-block; padding: 10px 22px; border-radius: 999px; text-decoration: none;
                   background: var(--ebw-accent, #7c3aed); color: #fff; font-weight: 700; font-size: 14px; }
    .ebw--banner { display: flex; align-items: center; gap: 12px; padding: 10px 14px; background: #111827; color: #f9fafb; }
    .ebw--banner .ebw__title { font-size: 14px; }
    .ebw--banner .ebw__cta { margin-top: 0; }
    .ebw__badge { display: inline-block; font-size: 10px; font-weight: 700; text-transform: uppercase;
                  letter-spacing: .04em; opacity: .75; margin-bottom: 4px; }
</style>
</head>
<body>
@php
    $theme = $config['theme'] ?? 'dark';
    $accent = $config['accent'] ?? '#7c3aed';
    $size = $config['size'] ?? 'medium';
    $cover = $event->coverImage();
    $when = collect([
        $event->date_str,
        $config['show_date'] ?? true ? $event->time_str : null,
    ])->filter()->implode(' · ');
    $where = $config['show_venue'] ?? true
        ? collect([$event->venue_name, $event->city, $event->state_code])->filter()->implode(', ')
        : '';
    $price = \App\Support\EventListing::fromPriceText($event);
@endphp

@if($type === 'ticket_button')
    <a class="ebw--button" href="{{ $eventUrl }}" target="_blank" rel="noopener"
       style="--ebw-accent: {{ e($accent) }}" data-ebw-cta>Get tickets</a>
@elseif($type === 'banner')
    <a class="ebw ebw--banner" href="{{ $eventUrl }}" target="_blank" rel="noopener" data-ebw-cta>
        <span class="ebw__badge">EventBite</span>
        <span class="ebw__title iu-flex-1">{{ $event->title }}</span>
        @if($when !== '')<span class="ebw__meta">{{ $when }}</span>@endif
        <span class="ebw__cta" style="--ebw-accent: {{ e($accent) }}">Tickets</span>
    </a>
@else
    <a class="ebw ebw--{{ in_array($theme, ['light','brand'], true) ? $theme : 'dark' }}"
       href="{{ $eventUrl }}" target="_blank" rel="noopener" data-ebw-cta
       style="--ebw-accent: {{ e($accent) }}; {{ $size === 'small' ? 'max-width:280px' : ($size === 'large' ? 'max-width:480px' : 'max-width:360px') }}">
        <div class="ebw__media" style="background-image:url('{{ e($cover->src ?? '') }}')"></div>
        <div class="ebw__body">
            <div class="ebw__badge">{{ $event->category ?: 'Event' }}</div>
            <div class="ebw__title">{{ $event->title }}</div>
            @if($when !== '')<div class="ebw__meta">{{ $when }}</div>@endif
            @if($where !== '')<div class="ebw__meta">{{ $where }}</div>@endif
            <div class="iu-display-flex iu-justify-content-space-between iu-align-items-center iu-gap-8px">
                @if(($config['show_price'] ?? true) && $price)<span class="iu-font-weight-800 iu-font-size-14px">{{ $price }}</span>@endif
                <span class="ebw__cta">View event</span>
            </div>
        </div>
    </a>
@endif

<script nonce="{{ $cspNonce ?? '' }}" src="/js/widget.js" data-event="{{ $event->id }}" data-track="{{ $trackUrl }}" async></script>
</body>
</html>
