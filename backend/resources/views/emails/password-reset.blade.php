@extends('emails._auth-shell')

@section('content')
<h1 style="margin:0 0 12px;font-size:20px;line-height:1.3;color:#07111F;">Reset your password</h1>
<p style="margin:0 0 16px;font-size:15px;line-height:1.6;">
    Hi {{ $user->first_name ?? $user->name ?? 'there' }}, we received a request to reset the
    password for your EventBite account ({{ $user->email ?? '' }}).
</p>
<p style="margin:0 0 8px;">
    <a href="{{ $resetUrl }}" style="display:inline-block;background:#07111F;color:#c7ff45;text-decoration:none;font-weight:700;font-size:15px;padding:12px 22px;border-radius:10px;">Reset my password</a>
</p>
<p style="margin:0 0 16px;font-size:13px;color:#64748b;">This link expires in 60 minutes and can be used once.</p>
<p style="margin:0;font-size:13px;color:#64748b;line-height:1.6;">
    Or paste this link into your browser:<br>
    <a href="{{ $resetUrl }}" style="color:#4f46e5;word-break:break-all;">{{ $resetUrl }}</a>
</p>
@endsection
