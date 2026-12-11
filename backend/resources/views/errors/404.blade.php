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
    <title>Page not found · EventBite</title>
    <link rel="stylesheet" href="@vasset('css/admin-console.min.css')">
    <link rel="stylesheet" href="@vasset('css/brand.min.css')">
</head>
<body class="ac-body">
    <main class="ac-content iu-max-width-560px iu-margin-12vh-auto-0">
        <div class="ac-card">
            <x-brand-logo variant="compact" />
            <div class="ac-card-body iu-padding-28px">
                <span class="ac-badge">404 · Page not found</span>
                <h1 class="iu-margin-12px-0-6px iu-font-size-22px">This page wandered off</h1>
                <p class="iu-margin-0 iu-color-var-ac-text-2">
                    The link may be old, the event may have ended, or the address may be mistyped.
                    Head back to discover what's happening near you.
                </p>
                <div class="ac-form-actions">
                    <a class="ac-btn ac-btn-dark" href="{{ url('/') }}">Discover events</a>
                    <a class="ac-btn" href="{{ route('events.index') }}">Browse all events</a>
                </div>
            </div>
        </div>
    </main>
</body>
</html>
