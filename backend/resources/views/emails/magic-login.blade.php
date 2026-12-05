@extends('emails._auth-shell')

@section('content')
<h1 style="margin:0 0 12px;font-size:20px;line-height:1.3;color:#07111F;">Sign in to EventBite</h1>
<p style="margin:0 0 16px;font-size:15px;line-height:1.6;">
    Use the button below to sign in to your EventBite account ({{ $email }}). No password needed.
</p>
<p style="margin:0 0 8px;">
    <a href="{{ $loginUrl }}" style="display:inline-block;background:#07111F;color:#c7ff45;text-decoration:none;font-weight:700;font-size:15px;padding:12px 22px;border-radius:10px;">Sign me in</a>
</p>
<p style="margin:0 0 16px;font-size:13px;color:#64748b;">This link expires in 15 minutes and can be used once.</p>
<p style="margin:0;font-size:13px;color:#64748b;line-height:1.6;">
    Or paste this link into your browser:<br>
    <a href="{{ $loginUrl }}" style="color:#4f46e5;word-break:break-all;">{{ $loginUrl }}</a>
</p>
<p style="margin:16px 0 0;font-size:13px;color:#64748b;line-height:1.6;">
    If you did not request this link, you can ignore this email — nobody can sign in without it.
</p>
@endsection
