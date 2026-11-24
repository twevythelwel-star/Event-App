{{--
    <x-chart kind="sales|orders|status" url="..." title="..." />
    Renders a Chart.js canvas fed by the host chartData endpoint. The canvas carries the
    data attributes public/js/charts.js looks for; include that script on the page.
--}}
@props(['kind' => 'sales', 'url' => null, 'title' => null, 'height' => '260px', 'exportable' => false])

<div class="eb-chart-panel" style="height: {{ $height }};">
    @if($title)<div class="eb-chart-panel-title" style="font-weight:600;font-size:.85rem;margin-bottom:.5rem;">{{ $title }}</div>@endif
    <div style="position:relative;height:calc(100% - {{ $title ? '1.75rem' : '0' }});">
        <canvas id="eb-chart-{{ $kind }}-{{ \Illuminate\Support\Str::random(6) }}"
                data-eb-chart="{{ $kind }}" data-eb-chart-url="{{ $url }}"></canvas>
    </div>
    @if($exportable && $url)
        <div style="margin-top:.5rem;text-align:right;">
            <a class="eb-btn eb-btn-ghost eb-btn-sm" href="{{ $url }}{{ str_contains($url, '?') ? '&' : '?' }}format=csv">Export CSV</a>
        </div>
    @endif
</div>
