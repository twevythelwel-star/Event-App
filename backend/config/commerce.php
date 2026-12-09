<?php

return [
    // Unpaid checkout holds inventory only for a bounded period. Provider attempts that are still
    // processing are excluded from expiry until reconciliation confirms their final state.
    'reservation_minutes' => (int) env('COMMERCE_RESERVATION_MINUTES', 15),
    // Post-event survey: % off tickets for the organizer's next event, given to each buyer who answers (0 turns it off).
    'reengagement_discount_percent' => (int) env('REENGAGEMENT_DISCOUNT_PERCENT', 10),
];
