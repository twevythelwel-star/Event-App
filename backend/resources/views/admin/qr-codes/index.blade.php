@extends('layouts.admin')

@section('title', 'QR Codes')
@section('breadcrumbs')<span aria-hidden="true">›</span><span aria-current="page">QR Codes</span>@endsection
@section('heading', 'QR Codes')
@section('subheading', 'Platform defaults for the look of admission QR codes.')

@section('content')
    @php($value = fn (string $field) => old($field, $settings->{$field}))
    @include('admin.partials.not-yet-applied')
    <form method="POST" action="{{ route('admin.console.qr-codes.update') }}">
        @csrf
        <section class="ac-card" aria-labelledby="qr-design-heading">
            <div class="ac-card-head"><h2 id="qr-design-heading">Design</h2></div>
            <div class="ac-card-body ac-form-row">
                <div class="ac-field">
                    <label for="qr_default_preset">Default style</label>
                    <select class="ac-select" id="qr_default_preset" name="qr_default_preset" @error('qr_default_preset') aria-invalid="true" @enderror>
                        @foreach($presets as $preset => $label)
                            <option value="{{ $preset }}" @selected($value('qr_default_preset') === $preset)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('qr_default_preset')<span class="ac-error">{{ $message }}</span>@enderror
                </div>
                <div class="ac-field">
                    <label for="qr_design_version">Design version</label>
                    <input class="ac-input" type="number" id="qr_design_version" name="qr_design_version" min="1" max="10" value="{{ $value('qr_design_version') }}" required @error('qr_design_version') aria-invalid="true" @enderror>
                    <span class="ac-hint">A number from 1 to 10.</span>
                    @error('qr_design_version')<span class="ac-error">{{ $message }}</span>@enderror
                </div>
            </div>
            <div class="ac-card-body">
                <label class="ac-check">
                    <input type="hidden" name="qr_enforce_design_rules" value="0">
                    <input type="checkbox" name="qr_enforce_design_rules" value="1" @checked((bool) $value('qr_enforce_design_rules'))>
                    <span><strong>Enforce design rules</strong><span class="ac-cell-sub">Hold custom QR designs to the platform's design rules.</span></span>
                </label>
                <div class="ac-form-actions"><button class="ac-btn ac-btn-primary" type="submit" data-loading-text="Saving…">Save QR code settings</button></div>
            </div>
        </section>
    </form>
@endsection
