@extends('layouts.app')

@section('title', 'Confirm sign-in - EventBite')
@section('robots', 'noindex, nofollow')
@section('page-title', 'Confirm sign-in')

@section('content')
<div class="eb-checkout" style="max-width: 460px; margin: 0 auto;">
    <section class="eb-card eb-checkout-body" aria-labelledby="magic-heading">
        <h1 id="magic-heading" class="eb-text-section-title" style="margin: 0 0 var(--space-2);">Sign in to EventBite</h1>
        <p class="eb-text-supporting" style="margin: 0 0 var(--space-4);">
            Continue as <strong>{{ $email }}</strong>. This link works once and expires 15 minutes after it was sent.
        </p>

        <form method="POST" action="{{ route('magic-login.consume') }}">
            @csrf
            <input type="hidden" name="email" value="{{ $email }}">
            <input type="hidden" name="token" value="{{ $token }}">
            <button type="submit" class="eb-btn eb-btn-primary" style="width: 100%;" data-prevent-double-submit="true">Sign me in</button>
        </form>

        <p class="eb-help-text" style="margin-top: var(--space-4);">
            Didn't ask for this? Close this page — nobody is signed in until the button is pressed.
            <a href="{{ route('login') }}">Back to sign in</a>
        </p>
    </section>
</div>
@endsection
