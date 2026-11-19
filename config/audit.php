<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Attempted-Identity HMAC Key
    |--------------------------------------------------------------------------
    |
    | Dedicated HMAC-SHA-256 key used to pseudonymise attempted login
    | identities. It must be distinct from APP_KEY, database credentials, and
    | every other secret. Missing, short, or reused keys fail application
    | startup before web traffic can reach an Identity request.
    |
    | Never commit a real value. Source it from the environment only.
    |
    */

    'identity_hmac_key' => env('AUDIT_IDENTITY_HMAC_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Retention
    |--------------------------------------------------------------------------
    |
    | Only security events receive an automatic retention date. Every other
    | category stores NULL, which means "no automatic deletion in SP-01" and
    | not an approved retention period.
    |
    */

    'retention' => [
        'security_days' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Purge
    |--------------------------------------------------------------------------
    */

    'purge' => [
        'chunk' => 500,
        'schedule_time' => '02:30',
    ],

    /*
    |--------------------------------------------------------------------------
    | Metadata Allowlist (U-26)
    |--------------------------------------------------------------------------
    |
    | Metadata is flat, plaintext, scalar-only, and allowlisted. Any change to
    | this list requires a reviewed configuration change.
    |
    */

    'metadata' => [
        'allowed_keys' => [
            'component',
            'reason_code',
            'status_from',
            'status_to',
            'auth_method',
            'template',
            'delivery_attempt',
            'error_class',
            'duration_ms',
            'request_method',
            'request_path',
            'queue',
            'hold_id',
            'retention_days',
            'profile_id',
            'caregiver_id',
            'outcome',
        ],

        // Matched as whole underscore-separated key segments, case-insensitively.
        'denied_keywords' => [
            'password',
            'passwd',
            'secret',
            'token',
            'authorization',
            'cookie',
            'session',
            'email',
            'otp',
            'code',
            'hash',
            'key',
            'credential',
        ],

        'max_keys' => 20,
        'max_bytes' => 8192,
        'max_string_length' => 500,
    ],

    /*
    |--------------------------------------------------------------------------
    | Operations Log Channel
    |--------------------------------------------------------------------------
    */

    'operations_channel' => 'operations',

];
