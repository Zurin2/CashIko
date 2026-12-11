<?php

/*
 * Billing catalogue for CashIko plans.
 *
 * Prices are in PHP for one monthly cycle. Both the pricing page and the
 * checkout preview read these numbers, so a price change is one edit.
 */
return [
    'currency' => 'PHP',

    // The spec calls for 30 days; calendar months would make proration fuzzy.
    'period_days' => 30,

    'prices' => [
        'basic' => 99.00,
        'premium' => 199.00,
    ],

    'labels' => [
        'basic' => 'Basic',
        'premium' => 'Premium',
    ],

    // Every method is routed through the mock PayMongo checkout for now.
    'methods' => [
        'gcash' => ['label' => 'GCash', 'hint' => 'Pay with your GCash wallet'],
        'maya' => ['label' => 'Maya', 'hint' => 'Pay with your Maya wallet'],
        'card' => ['label' => 'Card', 'hint' => 'Visa or Mastercard'],
    ],
];
