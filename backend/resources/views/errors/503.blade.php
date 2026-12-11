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
    <title>Back soon · EventBite</title>
    <link rel="stylesheet" href="@vasset('css/admin-console.min.css')">
    <link rel="stylesheet" href="@vasset('css/brand.min.css')">
</head>
<body class="ac-body">
    <main class="ac-content iu-max-width-560px iu-margin-12vh-auto-0 iu-text-align-center">
        <div class="ac-card">
            <div class="ac-card-body iu-padding-36px-28px">
                <x-brand-logo class="iu-margin-0-auto-18px" variant="icon" />
                <span class="ac-badge">Maintenance</span>
                <h1 class="iu-margin-12px-0-6px iu-font-size-22px">We'll be right back</h1>
                <p class="iu-margin-0-0-20px iu-color-var-ac-text-2">
                    EventBite is briefly offline while we make improvements.
                    Please check back in a few minutes — your tickets and orders are safe.
                </p>
                <a class="ac-btn ac-btn-dark" href="{{ url('/') }}">Try again</a>
            </div>
        </div>
    </main>
</body>
</html>
