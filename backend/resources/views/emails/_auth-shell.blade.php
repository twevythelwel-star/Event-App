{{-- Branded account-security emails (verification, password reset). Inline styles for mail clients. --}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'EventBite' }}</title>
</head>
<body style="margin:0;padding:24px;background:#f4f6f8;font-family:Arial,Helvetica,sans-serif;color:#142033;">
    <div style="max-width:600px;margin:0 auto;padding:0;background:#ffffff;border:1px solid #e4e9ef;border-radius:12px;overflow:hidden;">
        <div style="padding:20px 24px;background:#07111F;">
            <x-brand-logo variant="email" style="display:block;width:180px;max-width:100%;height:auto;border:0;" />
        </div>
        <div style="padding:24px;">
            @yield('content')
        </div>
        <div style="padding:16px 24px;border-top:1px solid #eef1f5;font-size:12px;color:#64748b;line-height:1.5;">
            EventBite · Events, tickets &amp; food<br>
            If you did not request this, you can safely ignore this email — your account stays unchanged.
        </div>
    </div>
</body>
</html>
