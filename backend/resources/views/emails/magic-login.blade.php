@extends('emails._auth-shell')

@section('content')
<h1 class="iu-margin-0-0-12px iu-font-size-20px iu-line-height-1-3 iu-color-07111f">Sign in to EventBite</h1>
<p class="iu-margin-0-0-16px iu-font-size-15px iu-line-height-1-6">
    Use the button below to sign in to your EventBite account ({{ $email }}). No password needed.
</p>
<p class="iu-margin-0-0-8px">
    <a class="iu-display-inline-block iu-background-07111f iu-color-c7ff45 iu-text-decoration-none iu-font-weight-700 iu-font-size-15px iu-padding-12px-22px iu-border-radius-10px" href="{{ $loginUrl }}">Sign me in</a>
</p>
<p class="iu-margin-0-0-16px iu-font-size-13px iu-color-64748b">This link expires in 15 minutes and can be used once.</p>
<p class="iu-margin-0 iu-font-size-13px iu-color-64748b iu-line-height-1-6">
    Or paste this link into your browser:<br>
    <a class="iu-color-4f46e5 iu-word-break-break-all" href="{{ $loginUrl }}">{{ $loginUrl }}</a>
</p>
<p class="iu-margin-16px-0-0 iu-font-size-13px iu-color-64748b iu-line-height-1-6">
    If you did not request this link, you can ignore this email — nobody can sign in without it.
</p>
@endsection
