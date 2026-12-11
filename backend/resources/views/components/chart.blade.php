{{--
    <x-chart kind="sales|orders|status" url="..." title="..." />
    Renders a Chart.js canvas fed by the host chartData endpoint. The canvas carries the
    data attributes public/js/charts.js looks for; include that script on the page.
--}}
@props(['kind' => 'sales', 'url' => null, 'title' => null, 'height' => '260px', 'exportable' => false])

<div class="eb-chart-panel" style="height: {{ $height }};">
    @if($title)<div class="eb-chart-panel-title iu-font-weight-600 iu-font-size-85rem iu-margin-bottom-5rem">{{ $title }}</div>@endif
    <div class="iu-position-relative" style="height:calc(100% - {{ $title ? '1.75rem' : '0' }})">
        <canvas id="eb-chart-{{ $kind }}-{{ \Illuminate\Support\Str::random(6) }}"
                data-eb-chart="{{ $kind }}" data-eb-chart-url="{{ $url }}"></canvas>
    </div>
    @if($exportable && $url)
        <div class="iu-margin-top-5rem iu-text-align-right">
            <a class="eb-btn eb-btn-ghost eb-btn-sm" href="{{ $url }}{{ str_contains($url, '?') ? '&' : '?' }}format=csv">Export CSV</a>
        </div>
    @endif
</div>
