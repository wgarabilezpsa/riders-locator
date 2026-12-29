<?php

return [
    'enabled' => in_array(env('APP_ENV'), ['local', 'testing'], true) && env('RIDERS_PROTOTYPE_ENABLED', false),
];
