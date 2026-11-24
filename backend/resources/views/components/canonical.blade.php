@props(['url' => null])

@if($url)
    <link rel="canonical" href="{{ $url }}">
@else
    <link rel="canonical" href="{{ url()->current() }}">
@endif
