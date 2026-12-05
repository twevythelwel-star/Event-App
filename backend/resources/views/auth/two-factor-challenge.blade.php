@extends('layouts.app')

@section('title', 'Two-factor verification - EventBite')
@section('robots', 'noindex, nofollow')
@section('page-title', 'Two-factor verification')

@section('content')
<div class="eb-checkout" style="max-width: 460px; margin: 0 auto;">
    <section class="eb-card eb-checkout-body" aria-labelledby="tfa-heading">
        <h1 id="tfa-heading" class="eb-text-section-title" style="margin: 0 0 var(--space-2);">Enter your authenticator code</h1>
        <p class="eb-text-supporting" style="margin: 0 0 var(--space-4);">
            One more step. Open your authenticator app and enter the 6-digit code to finish signing in.
        </p>

        @if ($errors->any())
            <x-alert type="danger" title="Verification failed">
                @foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach
            </x-alert>
        @endif

        <form method="POST" action="{{ route('two-factor.verify') }}" class="eb-stack" style="gap: var(--space-4);">
            @csrf
            <div class="eb-field">
                <label class="eb-label" for="code">Authentication code</label>
                <input id="code" name="code" type="text" autocomplete="one-time-code"
                       maxlength="32" required autofocus autocapitalize="off" spellcheck="false"
                       class="eb-input" style="font-size: 1.4rem; letter-spacing: 0.2em; text-align: center;"
                       placeholder="000000">
                <p class="eb-help-text">Codes refresh every 30 seconds and each one works once. Lost your phone? Enter one of your recovery codes (like <code>a1b2c-...</code>) instead.</p>
                @error('code')<p class="eb-field-error">{{ $message }}</p>@enderror
            </div>
            <button type="submit" class="eb-btn eb-btn-primary" style="width: 100%;">Verify and sign in</button>
        </form>

        <p class="eb-help-text" style="margin-top: var(--space-4);">
            <a href="{{ route('login') }}">Back to sign in</a> - no authenticator and no recovery codes? Contact support to recover your account.
        </p>
    </section>
</div>
@endsection