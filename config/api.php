<?php

return [

    /*
    |--------------------------------------------------------------------------
    | API Rate Limit
    |--------------------------------------------------------------------------
    |
    | The API middleware group applies the named "api" limiter. No threshold
    | is applied until the Project Owner approves one. When approved, set
    | max_attempts below; decay_seconds and the limiting key ("ip" or "user")
    | can then be tuned as part of the same policy decision.
    |
    | Authentication-specific limits, such as login throttling, are governed
    | separately by the Identity decisions and must not be added here.
    |
    */

    'rate_limit' => [
        'max_attempts' => env('API_RATE_LIMIT_MAX_ATTEMPTS'),
        'decay_seconds' => (int) env('API_RATE_LIMIT_DECAY_SECONDS', 60),
        'by' => env('API_RATE_LIMIT_BY', 'ip'),
    ],

];
