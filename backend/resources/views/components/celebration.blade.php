{{--
    Celebration banner for milestone moments (first purchase confirmed, ticket ready).
    Pure CSS particles; fully hidden for prefers-reduced-motion and screen readers get a
    single polite live region. Render only when the moment is real — never decoratively.

    Props:
      show   — render at all (default true)
      title  — headline, e.g. "You're all set"
      detail — supporting line
--}}
@props([
    'show' => true,
    'title' => "You're all set",
    'detail' => null,
])

@if($show)
<div class="eb-celebration" role="status">
    <span class="eb-celebration__particles" aria-hidden="true">
        @for($i = 0; $i < 14; $i++)
            <span class="eb-celebration__particle" style="--i: {{ $i }};"></span>
        @endfor
    </span>
    <span class="eb-celebration__icon" aria-hidden="true">
        <svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"/><path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"/><path d="M4 22h16"/><path d="M10 14.66V17c0 .55-.47.98-.97 1.21C7.85 18.75 7 20.24 7 22"/><path d="M14 14.66V17c0 .55.47.98.97 1.21C16.15 18.75 17 20.24 17 22"/><path d="M18 2H6v7a6 6 0 0 0 12 0V2Z"/></svg>
    </span>
    <span class="eb-celebration__text">
        <strong>{{ $title }}</strong>
        @if($detail)<span>{{ $detail }}</span>@endif
    </span>
</div>
@endif
