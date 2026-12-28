<?php

return [
    'driver_url' => env('DUSK_DRIVER_URL', 'http://127.0.0.1:9515'),
    'browser' => env('DUSK_BROWSER', 'chrome'),
    'headless' => env('DUSK_HEADLESS', false),
    'demo' => filter_var(env('DUSK_DEMO', false), FILTER_VALIDATE_BOOL),
    'demo_delay_ms' => max(0, (int) env('DUSK_DEMO_DELAY_MS', 800)),
    'artifacts' => env('DUSK_ARTIFACTS', 'storage/app/dusk-artifacts'),
];
