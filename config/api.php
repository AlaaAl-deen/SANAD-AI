<?php

return [

    /*
    |--------------------------------------------------------------------------
    | API Rate Limit
    |--------------------------------------------------------------------------
    |
    | The API middleware group applies the named "api" limiter. The default
    | is a modest per-IP ceiling suitable for the MVP; deployments may tune it
    | for their expected traffic and proxy configuration.
    |
    | Authentication-specific limits, such as login throttling, are governed
    | separately by the Identity decisions and must not be added here.
    |
    */

    'rate_limit' => [
        'max_attempts' => env('API_RATE_LIMIT_MAX_ATTEMPTS', 60),
        'decay_seconds' => (int) env('API_RATE_LIMIT_DECAY_SECONDS', 60),
        'by' => env('API_RATE_LIMIT_BY', 'ip'),
    ],

];
