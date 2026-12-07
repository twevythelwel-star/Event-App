{{--
    One card of the event studio form: the card, its heading and subtitle, and the anchor the studio navigation uses.

    Props:
      section    – the section key: the card's id is "studio-{section}" and data-studio-section is {section} (required)
      title      – the card heading (required)
      subtitle   – one line under the heading; or pass a <x-slot:subtitle> when it holds markup
      headingId  – id for the heading, when the card is labelled by it (aria-labelledby)

    Slots:
      subtitle   – the subtitle with markup (a link, for example)
      status     – a status chip beside the heading
--}}
@props([
    'section',
    'title',
    'subtitle' => null,
    'headingId' => null,
])

<section class="eb-panel card studio-section-card eb-m-0" id="studio-{{ $section }}" data-studio-section="{{ $section }}" {{ $attributes }}>
    <div class="eb-card-header card-header"><div>
        <h2 class="eb-card-title card-title"@if($headingId) id="{{ $headingId }}"@endif>{{ $title }}</h2>
        <p class="eb-card-subtitle card-subtitle">{{ $subtitle }}</p>
        {{ $status ?? '' }}
    </div></div>
    {{ $slot }}
</section>
