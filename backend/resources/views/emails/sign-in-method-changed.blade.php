@extends('emails._auth-shell')

@section('content')
<h1 class="iu-margin-0-0-12px iu-font-size-20px iu-line-height-1-3 iu-color-07111f">
    {{ $linked ? "{$providerLabel} sign-in added" : "{$providerLabel} sign-in removed" }}
</h1>
<p class="iu-margin-0-0-16px iu-font-size-15px iu-line-height-1-6">
    @if($linked)
        You can now sign in to your EventBite account ({{ $user->email }}) with {{ $providerLabel }}. Your password and two-factor settings are unchanged.
    @else
        {{ $providerLabel }} can no longer be used to sign in to your EventBite account ({{ $user->email }}).
    @endif
</p>
<p class="iu-margin-0-0-8px">
    <a class="iu-display-inline-block iu-background-07111f iu-color-c7ff45 iu-text-decoration-none iu-font-weight-700 iu-font-size-15px iu-padding-12px-22px iu-border-radius-10px" href="{{ $settingsUrl }}">Review sign-in methods</a>
</p>
<p class="iu-margin-16px-0-0 iu-font-size-13px iu-color-64748b iu-line-height-1-6">
    If this wasn't you, change your password, sign out other devices and turn on two-factor sign-in from your security settings right away.
</p>
@endsection
