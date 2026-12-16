<?php

/*
| Driver app (/api/driver/v1) settings -- the same app as the AntFast Cash order driver app, pointed at the Optimizer.
*/
return [
    // Where profile photos go.
    'disk' => env('DRIVER_APP_DISK', 'public'),

    // Returned by GET app/config so the app can force an update.
    'versions' => [
        'android' => ['min' => env('DRIVER_APP_ANDROID_MIN', '1.0.0'), 'latest' => env('DRIVER_APP_ANDROID_LATEST', '1.0.0'),
            'store_url' => env('DRIVER_APP_ANDROID_URL')],
        'ios' => ['min' => env('DRIVER_APP_IOS_MIN', '1.0.0'), 'latest' => env('DRIVER_APP_IOS_LATEST', '1.0.0'),
            'store_url' => env('DRIVER_APP_IOS_URL')],
    ],

    // How often the app sends GPS while a trip is active (seconds), and the most points per call.
    'location_interval_seconds' => (int) env('DRIVER_APP_LOCATION_INTERVAL', 20),
    'location_batch_max' => 100,

    // A time sent by the app for an action taken offline is trusted only when it is not older than this.
    'offline_max_age_minutes' => (int) env('DRIVER_APP_OFFLINE_MAX_AGE', 720),

    // The Optimizer has no delivery signature (POD): the app skips that screen.
    'pod_required' => false,

    // Loading and QC are confirmed by the driver, like every other stage.
    'plant_confirms' => false,

    // The geofence the app shows.
    'geofence' => ['enabled' => true, 'plant_radius_m' => 300, 'site_radius_m' => 200],

    'support_phone' => env('DRIVER_APP_SUPPORT_PHONE'),

    // PLACEHOLDER: no SMS provider is wired up. Outside production the sign-in code is this fixed code;
    // in production it is random and only in the log until an SMS provider is connected.
    'test_otp' => env('DRIVER_APP_TEST_OTP', '123456'),

    // The stages and the button texts of the app (GET app/config). Keys are the Optimizer's trip stages.
    'stages' => [
        'truck' => [
            'loading'  => ['Loading at plant', 'Loading done'],
            'qc'       => ['Quality check at plant', 'QC done · leave plant'],
            'travel'   => ['On the way to site', 'Arrived at site'],
            'insp'     => ['Site inspection', 'Start pouring'],
            'pouring'  => ['Pouring', 'Pouring done'],
            'cleaning' => ['Cleaning on site', 'Leave site'],
            'return'   => ['Returning to plant', 'Back at plant'],
        ],
        'pump' => [
            'qc'       => ['Getting ready', 'Leave for site'],
            'travel'   => ['On the way to site', 'Arrived at site'],
            'insp'     => ['Site inspection', 'Start installing'],
            'install'  => ['Installing pump', 'Pump installed · ready'],
            'pouring'  => ['Pumping', 'Pumping done'],
            'cleaning' => ['Cleaning on site', 'Leave site'],
            'return'   => ['Returning to yard', 'Back at yard'],
        ],
    ],

    // Which stages each login may record. A role that is not listed does every stage of its trips (truck driver, pump operator; the pump operator is the DCO of RMB).
    // A stage a login does not own shows "Waiting for ..." on its big button; Dispatch can still record it.
    //   qc_technician  plant QC and site inspection of truck and pump trips, with slump, temperature, cubes and remarks
    'role_stages' => [
        'qc_technician' => ['qc', 'insp'],
    ],
    'role_labels' => ['qc_technician' => 'the QC technician', 'operator' => 'the pump operator', 'driver' => 'the driver'],

    // QC technician: the readings asked at the site inspection of a truck trip (slump and temperature are required, cubes and remarks optional).
    'qc' => [
        'required_at' => 'insp',
        // A truck trip of an order that has a QC technician: the driver does not close these stages, the technician does
        // (plant QC and the site inspection). An order with no technician: the driver closes every stage as before.
        'driver_waits_stages' => array_values(array_filter(array_map('trim', explode(',', (string) env('DRIVER_APP_QC_DRIVER_WAITS_STAGES', 'qc,insp'))))),
        // The technician sees only the orders Dispatch assigned to him. false: he sees every order of his company's day.
        'only_assigned' => (bool) env('DRIVER_APP_QC_ONLY_ASSIGNED', true),
        // The roles that may assign a technician to an order (a comma separated list in DRIVER_APP_QC_ASSIGN_ROLES).
        'assign_roles' => array_values(array_filter(array_map('trim', explode(',', (string) env('DRIVER_APP_QC_ASSIGN_ROLES', 'Manager,Head,Group Admin'))))),
        // The technician is told of a pump job this many minutes before its planned plant QC.
        'notify_before_minutes' => 30,
        'slump_max_mm' => 300,
        'temperature_min_c' => 0,
        'temperature_max_c' => 60,
    ],
];
