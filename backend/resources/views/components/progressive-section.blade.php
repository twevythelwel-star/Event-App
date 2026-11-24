{{--
    Progressive disclosure section: a native <details> element, so it works without JavaScript.
    Browsers that support ::details-content animate the open/close; others toggle instantly.

    Props:
      id        – anchor id (optional)
      title     – heading shown in the summary bar (required)
      subtitle  – one-line explanation under the title
      summary   – right-aligned hint shown while collapsed, e.g. "3 confirmations needed"
      open      – render expanded (use when editing existing data or after validation errors)
      status    – 'complete' | 'incomplete' | 'optional' | null; renders a status chip
      icon      – short glyph for the leading badge (default '✦')
--}}
@props([
    'id' => null,
    'title',
    'subtitle' => null,
    'summary' => null,
    'open' => false,
    'status' => null,
    'icon' => '✦',
])

<details class="eb-progressive {{ $status ? 'is-' . $status : '' }}"@if($id) id="{{ $id }}"@endif{{ $open ? ' open' : '' }}>
    <summary class="eb-progressive-summary">
        <span class="eb-progressive-icon" aria-hidden="true">{{ $icon }}</span>
        <span class="eb-progressive-heading">
            <span class="eb-progressive-title">{{ $title }}</span>
            @if($subtitle)
                <span class="eb-progressive-subtitle">{{ $subtitle }}</span>
            @endif
        </span>
        <span class="eb-progressive-meta">
            @if($status)
                <span class="eb-section-status is-{{ $status }}">{{ ['complete' => 'Complete', 'incomplete' => 'Needs attention', 'optional' => 'Optional'][$status] ?? $status }}</span>
            @endif
            @if($summary)
                <span class="eb-progressive-hint">{{ $summary }}</span>
            @endif
            <span class="eb-progressive-chevron" aria-hidden="true">▾</span>
        </span>
    </summary>
    <div class="eb-progressive-body">
        {{ $slot }}
    </div>
</details>
