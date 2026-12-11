@extends('layouts.admin')

@section('title', 'Feature Flags')
@section('breadcrumbs')<span aria-hidden="true">›</span><span aria-current="page">Feature Flags</span>@endsection
@section('heading', 'Feature Flags')
@section('subheading', 'Platform features that can be switched on or off for every organizer.')

@section('content')
    @php($enabled = (array) old('feature_flags', $settings->feature_flags ?? []))
    @include('admin.partials.not-yet-applied')
    <form method="POST" action="{{ route('admin.console.feature-flags.update') }}">
        @csrf
        <section class="ac-card" aria-labelledby="flags-heading">
            <div class="ac-card-head"><h2 id="flags-heading">Features</h2></div>
            <div class="ac-card-body">
                <fieldset class="iu-border-0 iu-padding-0 iu-margin-0">
                    <legend class="ac-label">Switched on</legend>
                    @foreach($availableFlags as $flag => $label)
                        <label class="ac-check"><input type="checkbox" name="feature_flags[]" value="{{ $flag }}" @checked(in_array($flag, $enabled, true))> {{ $label }}</label>
                    @endforeach
                    @error('feature_flags')<span class="ac-error">{{ $message }}</span>@enderror
                </fieldset>
                <span class="ac-hint">Every change is recorded in the audit log.</span>
                <div class="ac-form-actions"><button class="ac-btn ac-btn-primary" type="submit" data-loading-text="Saving…">Save feature flags</button></div>
            </div>
        </section>
    </form>
@endsection
