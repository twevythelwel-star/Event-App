@extends('layouts.admin')

@section('title', 'Fraud Prevention')
@section('breadcrumbs')<span aria-hidden="true">›</span><span aria-current="page">Fraud Prevention</span>@endsection
@section('heading', 'Fraud Prevention')
@section('subheading', 'Platform limits for checkout. Amounts are in cents: 10000 is $100.00.')

@section('content')
    @php($value = fn (string $field) => old($field, $settings->{$field}))
    @include('admin.partials.not-yet-applied')
    <form method="POST" action="{{ route('admin.console.fraud.update') }}">
        @csrf
        <section class="ac-card" aria-labelledby="fraud-heading">
            <div class="ac-card-head"><h2 id="fraud-heading">Checkout limits</h2></div>
            <div class="ac-card-body">
                <label class="ac-check">
                    <input type="hidden" name="fraud_detection_enabled" value="0">
                    <input type="checkbox" name="fraud_detection_enabled" value="1" @checked((bool) $value('fraud_detection_enabled'))>
                    <span><strong>Fraud checks</strong><span class="ac-cell-sub">Switch the limits below on or off together.</span></span>
                </label>
            </div>
            <div class="ac-card-body ac-form-row">
                <div class="ac-field">
                    <label for="max_orders_per_ip_hour">Orders per network address per hour</label>
                    <input class="ac-input" type="number" id="max_orders_per_ip_hour" name="max_orders_per_ip_hour" min="1" max="100" value="{{ $value('max_orders_per_ip_hour') }}" required @error('max_orders_per_ip_hour') aria-invalid="true" @enderror>
                    <span class="ac-hint">From 1 to 100.</span>
                    @error('max_orders_per_ip_hour')<span class="ac-error">{{ $message }}</span>@enderror
                </div>
                <div class="ac-field">
                    <label for="max_amount_per_order_minor">Largest order (cents)</label>
                    <input class="ac-input" type="number" id="max_amount_per_order_minor" name="max_amount_per_order_minor" min="100" max="10000000" value="{{ $value('max_amount_per_order_minor') }}" required @error('max_amount_per_order_minor') aria-invalid="true" @enderror>
                    <span class="ac-hint">From $1.00 to $100,000.00.</span>
                    @error('max_amount_per_order_minor')<span class="ac-error">{{ $message }}</span>@enderror
                </div>
                <div class="ac-field">
                    <label for="require_3ds_above_minor">Ask the card's bank to confirm orders above (cents)</label>
                    <input class="ac-input" type="number" id="require_3ds_above_minor" name="require_3ds_above_minor" min="0" max="10000000" value="{{ $value('require_3ds_above_minor') }}" required @error('require_3ds_above_minor') aria-invalid="true" @enderror>
                    <span class="ac-hint">0 asks for every card payment.</span>
                    @error('require_3ds_above_minor')<span class="ac-error">{{ $message }}</span>@enderror
                </div>
            </div>
            <div class="ac-card-body">
                <span class="ac-hint">Suspicious scanning at the gate is shown in the <a href="{{ route('admin.console.fraud-monitor.index') }}">fraud monitor</a>.</span>
                <div class="ac-form-actions"><button class="ac-btn ac-btn-primary" type="submit" data-loading-text="Saving…">Save fraud prevention settings</button></div>
            </div>
        </section>
    </form>
@endsection
