<?php

/*
|--------------------------------------------------------------------------
| Wialon GPS (read-only)
|--------------------------------------------------------------------------
| Each company saves its own Wialon token (wialon_settings). The Optimizer only
| reads from Wialon: the vehicle list and positions. It never writes vehicles,
| drivers or geofences there.
|
| A Wialon unit is linked to a mixer / pump by NAME only ("TM 188" = "TM-188" =
| "TM-0188"). A missing, duplicate or changed name is flagged, never guessed.
*/

return [

    'host' => env('WIALON_HOST', 'https://hst-api.wialon.com'),

    'timeout' => (int) env('WIALON_TIMEOUT', 60),

    // How often the scheduler re-reads the vehicle list (minutes).
    'sync_minutes' => (int) env('WIALON_SYNC_MINUTES', 15),

    // A trip's vehicle is followed from this long before its planned loading until it is back.
    'follow_lead_minutes' => (int) env('WIALON_FOLLOW_LEAD_MINUTES', 120),

    // Stages that change by themselves from the GPS position, and stages that move on by themselves after a
    // tolerance. OFF (default): stages change only when the driver or Dispatch records them. The options are hidden
    // on Settings > GPS and no detection runs, whatever a company's saved setting says. Switch on: WIALON_AUTO_STAGES=true.
    'auto_stages_enabled' => (bool) env('WIALON_AUTO_STAGES', false),

    // Also publish each new truck position to Firestore for the live screens (needs the Firebase credentials).
    'firestore' => (bool) env('WIALON_FIRESTORE', true),

    // A reported position more than this far ahead of the company clock is a device clock error.
    'future_tolerance_minutes' => (int) env('WIALON_FUTURE_TOLERANCE_MINUTES', 5),

    // Stages that change from the GPS position (a company switches it on in Settings > GPS (Wialon)).
    // Radius around a plant / project site when the place has none of its own (same values as the Cash Order app).
    'stages' => [
        'plant_radius_m' => (int) env('WIALON_STAGES_PLANT_M', 300),
        'site_radius_m'  => (int) env('WIALON_STAGES_SITE_M', 200),
        // A truck is inside / outside a place when its last this-many positions agree.
        'points'         => (int) env('WIALON_STAGES_POINTS', 2),
        // Loading starts when the truck is at its plant, at the earliest this long before its planned loading start.
        'loading_early_minutes' => (int) env('WIALON_STAGES_LOADING_EARLY', 15),
        // Pouring starts when the truck stands (0 km/h) within this many metres of its pump for this many seconds,
        // and ends when it is farther than the exit distance from the pump.
        'pump_radius_m'      => (int) env('WIALON_STAGES_PUMP_M', 15),
        'pump_hold_seconds'  => (int) env('WIALON_STAGES_PUMP_HOLD', 60),
        'pump_exit_m'        => (int) env('WIALON_STAGES_PUMP_EXIT_M', 30),
    ],


    // Forecast against plan (live order popup). A delay up to this many minutes is on time.
    'forecast' => [
        'tolerance_minutes' => (int) env('WIALON_FORECAST_TOLERANCE', 10),
        // Roles that may approve or reject the action the forecast proposes (the Production Manager).
        'approver_roles' => ['Manager', 'Head', 'Group Admin'],
        // The staff told what the Production Manager decided (Dispatch): the decider is not told.
        'dispatch_roles' => ['Manager', 'Head', 'Group Admin'],
    ],

    // Unit-name codes and what they are, for a company that has not chosen yet.
    'default_codes' => [
        'TM'   => 'mixer',   // company truck mixers
        'HRT'  => 'mixer',   // hired truck mixers
        'CP'   => 'pump',    // company concrete pumps
        'HRCP' => 'pump',    // hired concrete pump
        'HCP'  => 'pump',
    ],
];
