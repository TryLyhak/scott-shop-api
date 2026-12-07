<?php

// Loyalty points settings, read from the .env file.
// The server uses these for every calculation; the browser only displays them.
return [
    // Switch the whole programme on or off (earning and redeeming)
    'enabled' => (bool) env('LOYALTY_ENABLED', true),

    // Points earned per $1 spent on goods (after coupon and points). 1 = $45.80 gives 45 points.
    'earn_rate' => (float) env('LOYALTY_EARN_RATE', 1),

    // What one point is worth at checkout, in dollars. 0.01 = 100 points are $1.
    'point_value' => (float) env('LOYALTY_POINT_VALUE', 0.01),

    // The fewest points a customer can use in one order
    'min_redeem' => (int) env('LOYALTY_MIN_REDEEM', 100),

    // Points can pay at most this percent of the goods (after flash prices and the coupon)
    'max_redeem_percent' => (int) env('LOYALTY_MAX_REDEEM_PERCENT', 50),

    // Months before earned points expire. Empty = never (the default).
    // Only the expiry date is recorded for now; no scheduled job removes points yet.
    'expiry_months' => env('LOYALTY_EXPIRY_MONTHS') ? (int) env('LOYALTY_EXPIRY_MONTHS') : null,
];
