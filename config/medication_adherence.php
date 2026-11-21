<?php

return [
    'grace_period_minutes' => 120,
    'timezone' => 'Asia/Riyadh',
    'reminder_max_attempts' => 10,
    'reminder_retry_delays' => [
        'unit' => 'minutes',
        'delays' => [1, 5, 15, 30, 60],
    ],
];
