<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    // Lock-screen Web Push (W3C Push API with VAPID, RFC 8292). Generate a key pair with `php artisan webpush:vapid`.
    // Leave the keys empty to disable push: messages are then recorded as not sent.
    'webpush' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'subject' => env('VAPID_SUBJECT', 'mailto:'.env('MAIL_FROM_ADDRESS', 'support@eventbite.app')),
        // The server POSTs to subscription endpoints, so only the browser vendors' push services are accepted
        // (a host matches itself or any subdomain). This keeps the endpoint from being used to reach other hosts.
        'allowed_hosts' => array_filter(explode(',', (string) env('VAPID_ALLOWED_PUSH_HOSTS',
            'fcm.googleapis.com,android.googleapis.com,updates.push.services.mozilla.com,push.services.mozilla.com,push.apple.com,notify.windows.com'))),
    ],

    // SMS (and optional WhatsApp) notifications. Leave TWILIO_ACCOUNT_SID empty to disable sending:
    // messages are then recorded as not sent instead of being simulated.
    'twilio' => [
        'account_sid' => env('TWILIO_ACCOUNT_SID'),
        'auth_token' => env('TWILIO_AUTH_TOKEN'),
        'from' => env('TWILIO_FROM'),
        'messaging_service_sid' => env('TWILIO_MESSAGING_SERVICE_SID'),
        // Public base URL Twilio can reach for delivery callbacks (defaults to APP_URL when that is public)
        'status_callback_base' => env('TWILIO_STATUS_CALLBACK_BASE'),
    ],

    // Address lookup and map previews for event venues. Leave the provider empty to run without maps: hosts still
    // enter and confirm the address, and no map pin is shown. mapbox_token is used server-side for lookups;
    // mapbox_public_token (a URL-restricted "pk." token) is the one placed in map image URLs, when set.
    'maps' => [
        'provider' => env('MAPS_PROVIDER'),
        'mapbox_token' => env('MAPBOX_TOKEN'),
        'mapbox_public_token' => env('MAPBOX_PUBLIC_TOKEN'),
    ],

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
     * Google Wallet passes. Issuer ID from the Google Pay & Wallet Console; the service account
     * JSON is provided as a base64-encoded string (GOOGLE_WALLET_SERVICE_ACCOUNT_B64) or a raw
     * JSON string in GOOGLE_WALLET_SERVICE_ACCOUNT. Without both, Google Wallet buttons are hidden.
     */
    'google_wallet' => [
        'issuer_id' => env('GOOGLE_WALLET_ISSUER_ID'),
        'service_account' => env('GOOGLE_WALLET_SERVICE_ACCOUNT_B64')
            ? base64_decode((string) env('GOOGLE_WALLET_SERVICE_ACCOUNT_B64'), true)
            : env('GOOGLE_WALLET_SERVICE_ACCOUNT'),
    ],

    /*
     * Social sign-in (Google/Apple via Socialite). Buttons stay hidden until
     * client id + secret are configured. Redirect URIs must match the provider
     * console exactly: {APP_URL}/login/{provider}/callback.
     */
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', env('APP_URL').'/login/google/callback'),
    ],

    'apple' => [
        'client_id' => env('APPLE_CLIENT_ID'),
        'client_secret' => env('APPLE_CLIENT_SECRET'),
        'redirect' => env('APPLE_REDIRECT_URI', env('APP_URL').'/login/apple/callback'),
    ],

    /*
     * Marketing pixels rendered on public pages when configured. IDs only —
     * nothing is loaded until the matching env var is set.
     */
    'marketing' => [
        'facebook_pixel_id' => env('FACEBOOK_PIXEL_ID'),
        'google_analytics_id' => env('GOOGLE_ANALYTICS_ID'),
    ],

];
