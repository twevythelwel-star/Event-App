@extends('layouts.app')

@section('title', 'Policies and legal information — EventBite')
@section('page-title', 'Policies')

@section('content')
<div class="eb-stack eb-legal iu-gap-var-layout-section-gap iu-max-width-900px">
    <x-page-header title="Policies and legal information" description="The terms, policies and notices that apply when you use EventBite." />
    @include('legal._notice')
    <nav aria-label="Policies" class="eb-grid-2 iu-gap-0-75rem">
        @foreach($pages as $slug => $page)
            <a class="eb-card iu-padding-1rem-1-25rem iu-color-inherit iu-text-decoration-none" href="{{ $slug === 'jurisdictions' ? route('legal.jurisdictions') : route('legal.show', $slug) }}">
                <span class="iu-display-block iu-font-weight-700 iu-color-var-color-accent">{{ $page['title'] }}</span>
                <span class="eb-help-text iu-display-block">{{ $page['summary'] }}</span>
                <span class="eb-help-text iu-display-block">For: {{ $page['audience'] }}</span>
            </a>
        @endforeach
    </nav>
</div>
@endsection
