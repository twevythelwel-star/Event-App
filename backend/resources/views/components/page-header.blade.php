{{--
    Standard page heading for every app page: breadcrumbs, title, short description, an optional badge and
    the page's primary actions (slot "actions").
    Props: title, description, breadcrumbs (['Label' => url, ..., 'Current page' => null]), badge.
--}}
@props([
    'title',
    'description' => null,
    'breadcrumbs' => [],
    'badge' => null,
])

<header {{ $attributes->merge(['class' => 'eb-page-header']) }}>
    <div class="iu-min-width-0">
        @if($breadcrumbs)
            <nav aria-label="Breadcrumb" class="eb-text-label iu-display-flex iu-flex-wrap-wrap iu-gap-var-space-2 iu-margin-bottom-var-space-2 iu-color-var-color-text-muted">
                @foreach($breadcrumbs as $label => $url)
                    @if($url)
                        <a class="iu-color-var-color-text-secondary" href="{{ $url }}">{{ $label }}</a>
                        <span aria-hidden="true">&rsaquo;</span>
                    @else
                        <span class="iu-color-var-color-text-primary" aria-current="page">{{ $label }}</span>
                    @endif
                @endforeach
            </nav>
        @endif
        <div class="eb-cluster">
            <h1 class="eb-text-page-title eb-m-0">{{ $title }}</h1>
            @if($badge)<span class="eb-badge eb-badge-purple">{{ $badge }}</span>@endif
        </div>
        @if($description)
            <p class="eb-text-supporting iu-margin-var-space-2-0-0 iu-max-width-68ch">{{ $description }}</p>
        @endif
    </div>
    @isset($actions)
        <div class="eb-cluster">{{ $actions }}</div>
    @endisset
</header>
