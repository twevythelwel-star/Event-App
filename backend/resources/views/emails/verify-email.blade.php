@extends('emails._auth-shell')

@section('content')
<h1 style="margin:0 0 12px;font-size:20px;line-height:1.3;color:#07111F;">Verify your email address</h1>
<p style="margin:0 0 16px;font-size:15px;line-height:1.6;">
    Hi {{ $user->first_name ?? $user->name }}, thanks for joining EventBite. Confirm your email
    address to secure your account and receive your tickets, orders and updates.
</p>
<p style="margin:0 0 24px;">
    <a href="{{ $verifyUrl }}" style="display:inline-block;background:#07111F;color:#c7ff45;text-decoration:none;font-weight:700;font-size:15px;padding:12px 22px;border-radius:10px;">Verify my email</a>
</p>
<p style="margin:0;font-size:13px;color:#64748b;line-height:1.6;">
    Or paste this link into your browser:<br>
    <a href="{{ $verifyUrl }}" style="color:#4f46e5;word-break:break-all;">{{ $verifyUrl }}</a>
</p>
@endsection
