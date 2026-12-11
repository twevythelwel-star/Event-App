@extends('emails._auth-shell')

@section('content')
<h1 class="iu-margin-0-0-12px iu-font-size-20px iu-line-height-1-3 iu-color-07111f">Reset your password</h1>
<p class="iu-margin-0-0-16px iu-font-size-15px iu-line-height-1-6">
    Hi {{ $user->first_name ?? $user->name ?? 'there' }}, we received a request to reset the
    password for your EventBite account ({{ $user->email ?? '' }}).
</p>
<p class="iu-margin-0-0-8px">
    <a class="iu-display-inline-block iu-background-07111f iu-color-c7ff45 iu-text-decoration-none iu-font-weight-700 iu-font-size-15px iu-padding-12px-22px iu-border-radius-10px" href="{{ $resetUrl }}">Reset my password</a>
</p>
<p class="iu-margin-0-0-16px iu-font-size-13px iu-color-64748b">This link expires in 60 minutes and can be used once.</p>
<p class="iu-margin-0 iu-font-size-13px iu-color-64748b iu-line-height-1-6">
    Or paste this link into your browser:<br>
    <a class="iu-color-4f46e5 iu-word-break-break-all" href="{{ $resetUrl }}">{{ $resetUrl }}</a>
</p>
@endsection
