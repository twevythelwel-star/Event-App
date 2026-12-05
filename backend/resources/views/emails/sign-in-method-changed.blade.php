@extends('emails._auth-shell')

@section('content')
<h1 style="margin:0 0 12px;font-size:20px;line-height:1.3;color:#07111F;">
    {{ $linked ? "{$providerLabel} sign-in added" : "{$providerLabel} sign-in removed" }}
</h1>
<p style="margin:0 0 16px;font-size:15px;line-height:1.6;">
    @if($linked)
        You can now sign in to your EventBite account ({{ $user->email }}) with {{ $providerLabel }}. Your password and two-factor settings are unchanged.
    @else
        {{ $providerLabel }} can no longer be used to sign in to your EventBite account ({{ $user->email }}).
    @endif
</p>
<p style="margin:0 0 8px;">
    <a href="{{ $settingsUrl }}" style="display:inline-block;background:#07111F;color:#c7ff45;text-decoration:none;font-weight:700;font-size:15px;padding:12px 22px;border-radius:10px;">Review sign-in methods</a>
</p>
<p style="margin:16px 0 0;font-size:13px;color:#64748b;line-height:1.6;">
    If this wasn't you, change your password, sign out other devices and turn on two-factor sign-in from your security settings right away.
</p>
@endsection
