@extends('layouts.app')

@section('title', 'Enter SMS code — EventBite')
@section('robots', 'noindex, nofollow')
@section('page-title', 'Enter SMS sign-in code')

@section('content')
<div class="eb-checkout iu-max-width-460px iu-margin-0-auto">
    @if(session('status'))
        <x-alert type="info">{{ session('status') }}</x-alert>
    @endif
    @if($errors->any())
        <x-alert type="error">{{ $errors->first() }}</x-alert>
    @endif

    <section class="eb-card eb-checkout-body" aria-labelledby="sms-otp-heading">
        <h1 id="sms-otp-heading" class="eb-text-section-title iu-margin-0-0-var-space-2">Enter your 6-digit SMS code</h1>
        <p class="eb-text-supporting iu-margin-0-0-var-space-4">
            We sent a one-time code to <strong>{{ $phone }}</strong>. Enter it below within 10 minutes to sign in.
        </p>

        <form method="POST" action="{{ route('sms-otp.verify') }}" class="eb-stack">
            @csrf
            <input type="hidden" name="phone" value="{{ $phone }}">
            <x-form-field
                name="code"
                label="6-digit verification code"
                :value="old('code')"
                placeholder="123456"
                :required="true"
                :error="$errors->first('code')"
            />
            <button type="submit" class="eb-btn eb-btn-primary iu-width-100" data-prevent-double-submit="true">
                Verify &amp; sign in
            </button>
        </form>

        <p class="eb-help-text iu-margin-top-var-space-4">
            Wrong number or didn't receive a text?
            <a href="{{ route('login') }}">Back to sign in</a>
        </p>
    </section>
</div>
@endsection
