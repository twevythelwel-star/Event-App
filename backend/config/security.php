<?php

return [
    /*
    | Strict-Transport-Security max-age in seconds, sent on HTTPS responses outside local and testing
    | (App\Http\Middleware\SecurityHeaders). One year by default; 0 turns the header off.
    */
    'hsts_max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 31536000),

    /*
    | Proxies whose X-Forwarded-* headers are trusted, so the app knows a request arrived over HTTPS and the
    | visitor's real IP. Defaults to loopback and private RFC-1918 / ULA load-balancer ranges so public internet
    | clients can never spoof X-Forwarded-For to bypass rate limits. Production forbids "*".
    */
    'trusted_proxies' => env('TRUSTED_PROXIES', '127.0.0.1,::1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,fc00::/7'),

    /*
    | Content-Security-Policy mode (App\Http\Middleware\SecurityHeaders):
    |   report  — violations are reported to /csp-report and logged, nothing is blocked (default)
    |   enforce — violations are blocked by the browser
    |   off     — no CSP header is sent
    | Flip to "enforce" only after report-mode traffic shows no legitimate violations.
    */
    'csp_mode' => env('CSP_MODE', 'report'),

    /*
    | Whether registration checks that the email's domain can receive mail (a DNS lookup, App\Http\Requests\
    | RegisterRequest). On everywhere by default; the test suite turns it off (phpunit.xml) because it has no network.
    */
    'verify_registration_email_domain' => (bool) env('SECURITY_VERIFY_REGISTRATION_EMAIL_DOMAIN', true),

    /*
    | Whether the platform setting "mandatory_2fa_for_admins" is enforced (App\Http\Middleware\EnsureTwoFactorEnrolled).
    | On everywhere by default. A local .env turns it off so the seeded demo administrators can sign in without
    | enrolling an authenticator app; the admin console setting still decides when this is on.
    */
    'enforce_admin_two_factor' => (bool) env('SECURITY_ENFORCE_ADMIN_TWO_FACTOR', true),
];
