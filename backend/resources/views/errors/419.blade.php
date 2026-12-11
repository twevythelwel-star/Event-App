<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="#07111F" media="(prefers-color-scheme: dark)">
    <meta name="theme-color" content="#F4F6FA" media="(prefers-color-scheme: light)">
    <meta property="og:site_name" content="EventBite">
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('icons/eventbite-app-32.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('icons/eventbite-app-180.png') }}">
    <link rel="manifest" href="{{ asset('site.webmanifest') }}">
    <title>Session expired · EventBite</title>
    <link rel="stylesheet" href="@vasset('css/admin-console.min.css')">
    <link rel="stylesheet" href="@vasset('css/brand.min.css')">
</head>
<body class="ac-body">
    <main class="ac-content iu-max-width-560px iu-margin-12vh-auto-0">
        <div class="ac-card">
            <x-brand-logo variant="compact" />
            <div class="ac-card-body iu-padding-28px">
                <span class="ac-badge">419 · Session expired</span>
                <h1 class="iu-margin-12px-0-6px iu-font-size-22px">Your session timed out</h1>
                <p class="iu-margin-0 iu-color-var-ac-text-2">
                    For your security, EventBite signs you out after a period of inactivity or
                    when you sign in on another device. Nothing was submitted — please sign in
                    again to continue.
                </p>
                <div class="ac-form-actions">
                    <a class="ac-btn ac-btn-dark" href="{{ route('login') }}">Sign in again</a>
                    <a class="ac-btn" href="{{ url('/') }}">Go to EventBite</a>
                </div>
            </div>
        </div>
    </main>
</body>
</html>
