<?php

return [
    'proxies' => array_values(array_filter(
        array_map('trim', explode(',', env('RIDERS_TRUSTED_PROXIES', ''))),
        fn (string $ip) => filter_var($ip, FILTER_VALIDATE_IP),
    )),
];
