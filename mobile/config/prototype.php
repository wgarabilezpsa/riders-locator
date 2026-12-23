<?php

return [
    'api_origin' => env('RIDERS_PROTOTYPE_API_ORIGIN', ''),
    'guidance_provider' => env('RIDERS_PROTOTYPE_GUIDANCE_PROVIDER', 'ferrostar'),
    'guidance_mode' => env('RIDERS_PROTOTYPE_GUIDANCE_MODE', 'motor_scooter'),
    'valhalla_url' => env('RIDERS_PROTOTYPE_VALHALLA_URL', 'https://valhalla1.openstreetmap.de/route'),
    'google_navigation_key' => env('RIDERS_GOOGLE_NAVIGATION_API_KEY', ''),
];
