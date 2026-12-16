<?php

/*
| Customer app (/api/customer/v1) settings: the customer-facing side of the RMB Optimizer.
|
| A customer signs in with the mobile number saved on his customer record. The app shows his orders, where each truck is
| in its trip, the forecast and the truck on a map. It does not place orders (they go through the ERP) and has no payment.
*/
return [
    // PLACEHOLDER: no SMS provider is wired up. Outside production the sign-in code is this fixed code;
    // in production it is random and only in the log until an SMS provider is connected.
    'test_otp' => env('CUSTOMER_APP_TEST_OTP', '123456'),

    'otp' => ['max_attempts' => 5, 'resend_after_seconds' => 30, 'max_resends' => 5, 'minutes_valid' => 10],

    // Returned by GET app/config so the app can force an update.
    'versions' => [
        'android' => ['min' => env('CUSTOMER_APP_ANDROID_MIN', '1.0.0'), 'latest' => env('CUSTOMER_APP_ANDROID_LATEST', '1.0.0'), 'store_url' => env('CUSTOMER_APP_ANDROID_URL')],
        'ios'     => ['min' => env('CUSTOMER_APP_IOS_MIN', '1.0.0'), 'latest' => env('CUSTOMER_APP_IOS_LATEST', '1.0.0'), 'store_url' => env('CUSTOMER_APP_IOS_URL')],
    ],

    'support_phone' => env('CUSTOMER_APP_SUPPORT_PHONE'),

    // How far ahead the Upcoming tab looks (days).
    'upcoming_days' => 30,

    // A truck this close to the site (km) is "near the site".
    'near_site_km' => 1.0,

    // The words the customer sees for each stage of a trip. [label]. They are the Optimizer's stage keys.
    'stages' => [
        'truck' => [
            'loading'  => 'Being loaded at the plant',
            'qc'       => 'Quality check at the plant',
            'travel'   => 'On the way to your site',
            'insp'     => 'Site inspection',
            'pouring'  => 'Pouring',
            'cleaning' => 'Truck cleaning',
            'return'   => 'Truck returning',
        ],
        'pump' => [
            'qc'       => 'Pump getting ready',
            'travel'   => 'Pump on the way to your site',
            'insp'     => 'Site inspection',
            'install'  => 'Pump being installed',
            'pouring'  => 'Pumping',
            'cleaning' => 'Pump cleaning',
            'return'   => 'Pump returning',
        ],
    ],

    // The words for the state of the whole order.
    'order_status' => [
        'scheduled' => 'Scheduled',
        'delivering' => 'Delivering',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
    ],

    // The notifications (customer:notify, every minute). A delay is told again each time it grows by this many minutes.
    'notify' => [
        'delay_step_minutes' => 15,
        // Only orders of the last / next days are looked at.
        // An event older than this (minutes) is not told: the first run after a deploy must not tell about yesterday.
        'max_age_minutes' => 180,
        'days_back' => 1,
        'days_ahead' => 1,
    ],
];
