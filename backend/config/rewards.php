<?php

return [

    /*
    |--------------------------------------------------------------------------
    | EVENTBITE Rewards & Loyalty Configuration
    |--------------------------------------------------------------------------
    |
    | All point values are configurable. Purchase points are awarded per major
    | currency unit spent (e.g. points_per_currency_unit = 1 awards 1 point per
    | JMD 1.00 / USD 1.00 spent).
    |
    */

    // Points earned per 1.00 major unit of order total (applied to the order's own currency).
    'points_per_currency_unit' => (float) env('REWARDS_POINTS_PER_CURRENCY_UNIT', 1),

    // Flat points awarded when a ticket is admitted (checked in) at the gate.
    'attendance_points' => (int) env('REWARDS_ATTENDANCE_POINTS', 50),

    // Points for buying early: when the order is placed within this many hours
    // before the event's starts_at (or event_date_iso when starts_at is null).
    'early_purchase_window_hours' => (int) env('REWARDS_EARLY_PURCHASE_WINDOW_HOURS', 72),
    'early_purchase_points' => (int) env('REWARDS_EARLY_PURCHASE_POINTS', 25),

    // Referral rewards.
    'referral_referrer_points' => (int) env('REWARDS_REFERRER_POINTS', 250),
    'referral_referee_points' => (int) env('REWARDS_REFEREE_POINTS', 100),
    // A referee only converts (triggers rewards) on their first paid order.
    'referral_conversion_requires_paid_order' => true,
    // Maximum converted referrals rewarded per referrer per rolling window (fraud cap).
    'referral_max_rewards_per_window' => (int) env('REWARDS_REFERRAL_MAX_PER_WINDOW', 20),
    'referral_window_days' => (int) env('REWARDS_REFERRAL_WINDOW_DAYS', 30),

    // Optional points expiration: null disables it. When set, points older than
    // this many days expire (lazily evaluated on balance reads).
    'points_expiry_days' => env('REWARDS_POINTS_EXPIRY_DAYS') !== null
        ? (int) env('REWARDS_POINTS_EXPIRY_DAYS')
        : null,

    // Minimum points a user must hold before they may redeem.
    'min_redemption_points' => (int) env('REWARDS_MIN_REDEMPTION_POINTS', 1),

    // Referral code alphabet excludes ambiguous characters (0/O, 1/I/L).
    'referral_code_length' => 8,

];
