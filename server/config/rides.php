<?php

return [
    'capacity' => filter_var(env('RIDERS_RIDE_CAPACITY', 20), FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 2, 'max_range' => 255],
    ]),
    'pilot_required' => ! in_array(env('APP_ENV'), ['local', 'testing'], true) || env('RIDERS_PILOT_REQUIRED', true),
    'lifetime_minutes' => (int) env('RIDERS_RIDE_MINUTES', 720),
    'leader_hours' => (int) env('RIDERS_LEADER_HOURS', 24),
    'enrollment_minutes' => (int) env('RIDERS_ENROLLMENT_MINUTES', 60),
    'device_hours' => (int) env('RIDERS_DEVICE_HOURS', 168),
    'android_sha256' => env('RIDERS_ANDROID_SHA256'),
    'enabled' => env('RIDERS_RIDE_ENABLED', false),
];
