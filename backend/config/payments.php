<?php

/*
 * Payment processors. Credentials come from the environment only and are never stored in the database
 * or shown in the admin console. A processor whose credentials are missing is treated as not configured,
 * and its methods are never offered at checkout. The platform administrator must also approve it
 * (Admin -> Platform settings) before any organiser can turn its methods on.
 */
return [

    'stripe' => [
        'secret_key' => env('STRIPE_SECRET_KEY'),
        'publishable_key' => env('STRIPE_PUBLISHABLE_KEY'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'api_base' => env('STRIPE_API_BASE', 'https://api.stripe.com'),
        // Seconds a webhook signature timestamp may be old before the event is refused (replay protection).
        'webhook_tolerance' => (int) env('STRIPE_WEBHOOK_TOLERANCE', 300),
        // Currencies this account settles; methods are hidden for events in any other currency.
        'currencies' => array_values(array_filter(array_map('trim', explode(',', (string) env('STRIPE_CURRENCIES', 'USD'))))),
        // When true, due scheduled payouts are dispatched to organizers' connected Stripe
        // accounts automatically; payout.paid/payout.failed webhooks complete them.
        'auto_payouts' => (bool) env('STRIPE_AUTO_PAYOUTS', false),
        // Smallest charge Stripe accepts, in minor units, per currency.
        'minimum_minor' => ['USD' => 50],
        'reconciliation' => [
            'enabled' => (bool) env('STRIPE_RECONCILIATION_ENABLED', true),
            'stale_minutes' => (int) env('PAYMENT_RECONCILIATION_STALE_MINUTES', 5),
            'batch_size' => (int) env('PAYMENT_RECONCILIATION_BATCH_SIZE', 100),
        ],
    ],

    /*
     * Settlement & payout transparency. Fees are expressed in basis points (1% = 100 bp) and a
     * fixed minor-unit amount; all settlement arithmetic is exact integer minor units.
     */
    'settlement' => [
        // Days a succeeded payment waits before it becomes eligible for payout.
        'payout_delay_days' => (int) env('SETTLEMENT_PAYOUT_DELAY_DAYS', 2),
        // Platform fee taken from each settled payment, in basis points of the gross.
        'platform_fee_bp' => (int) env('SETTLEMENT_PLATFORM_FEE_BP', 500),
        // Payment processing fee: basis points of the gross plus a fixed minor-unit amount.
        'processing_fee_bp' => (int) env('SETTLEMENT_PROCESSING_FEE_BP', 290),
        'processing_fee_fixed_minor' => (int) env('SETTLEMENT_PROCESSING_FEE_FIXED_MINOR', 30),
        // Currency conversion fee, applied only when the payment currency differs from the
        // platform settlement currency below.
        'currency_conversion_fee_bp' => (int) env('SETTLEMENT_CONVERSION_FEE_BP', 0),
        'settlement_currency' => env('SETTLEMENT_CURRENCY', 'USD'),
        // How often eligible settlements are batched into payouts per organizer.
        'payout_schedule' => env('SETTLEMENT_PAYOUT_SCHEDULE', 'weekly'), // daily, weekly, monthly
        'payout_method' => env('SETTLEMENT_PAYOUT_METHOD', 'bank_transfer'),
    ],

    'paypal' => [
        'client_id' => env('PAYPAL_CLIENT_ID'),
        'client_secret' => env('PAYPAL_CLIENT_SECRET'),
        'webhook_id' => env('PAYPAL_WEBHOOK_ID'),
        'mode' => env('PAYPAL_MODE', 'sandbox'), // sandbox or live
        'currencies' => array_values(array_filter(array_map('trim', explode(',', (string) env('PAYPAL_CURRENCIES', 'USD'))))),
    ],

];
