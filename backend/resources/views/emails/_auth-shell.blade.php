{{-- Branded account-security emails (verification, password reset). Inline styles for mail clients. --}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'EventBite' }}</title>
</head>
<body class="iu-margin-0 iu-padding-24px iu-background-f4f6f8 iu-font-family-arial-helvetica-sans-serif iu-color-142033">
    <div class="iu-max-width-600px iu-margin-0-auto iu-padding-0 iu-background-ffffff iu-border-1px-solid-e4e9ef iu-border-radius-12px iu-overflow-hidden">
        <div class="iu-padding-20px-24px iu-background-07111f">
            <x-brand-logo class="iu-display-block iu-width-180px iu-max-width-100 iu-height-auto iu-border-0" variant="email" />
        </div>
        <div class="iu-padding-24px">
            @yield('content')
        </div>
        <div class="iu-padding-16px-24px iu-border-top-1px-solid-eef1f5 iu-font-size-12px iu-color-64748b iu-line-height-1-5">
            EventBite · Events, tickets &amp; food<br>
            If you did not request this, you can safely ignore this email — your account stays unchanged.
        </div>
    </div>
</body>
</html>
