<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/app/Modules/Intelligence/Application/AssistantFactBuilder.php';

use App\Modules\Intelligence\Application\AssistantFactBuilder;

$requestId = 'b645fbe5-093d-4aab-ae4b-d680035f12ac';
$integerStatistic = static fn (int $count, string $mean, int $minimum, int $maximum): array => [
    'reading_count' => $count,
    'mean' => $mean,
    'minimum' => $minimum,
    'maximum' => $maximum,
];
$trend = static fn (bool $requested): array => $requested
    ? ['status' => 'complete', 'delta' => '1.00', 'percent_delta' => '2.50', 'direction' => 'higher']
    : ['status' => 'not_requested', 'delta' => null, 'percent_delta' => null, 'direction' => null];
$builder = new AssistantFactBuilder();

foreach ([true, false] as $includeComparison) {
    $analytics = [
        'contract_version' => '1',
        'request_id' => $requestId,
        'status' => 'complete',
        'analysis' => [
            'period' => '7d',
            'timezone' => 'Asia/Aden',
            'as_of' => '2026-11-25T12:00:00Z',
            'comparison_window' => $includeComparison
                ? ['start_utc' => '2026-11-18T00:00:00Z', 'end_utc' => '2026-11-25T00:00:00Z']
                : null,
        ],
        'summary' => ['blood_pressure' => 'complete', 'blood_glucose' => 'complete'],
        'metrics' => [
            'blood_pressure' => [
                'reading_count' => 2,
                'unit' => 'mmHg',
                'systolic' => $integerStatistic(2, '120.00', 120, 130),
                'diastolic' => $integerStatistic(2, '80.00', 70, 90),
                'pulse' => $integerStatistic(2, '70.00', 60, 80),
            ],
            'blood_glucose' => [
                'reading_count' => 2,
                'unit' => 'mmol/L',
                'mean' => '5.50',
                'minimum' => '4.00',
                'maximum' => '7.00',
            ],
        ],
        'data_quality' => [
            'included' => [
                'current' => ['blood_pressure' => 2, 'blood_glucose' => 2],
                'comparison' => [
                    'blood_pressure' => $includeComparison ? 2 : 0,
                    'blood_glucose' => $includeComparison ? 2 : 0,
                ],
            ],
            'null_pulse_count' => ['current' => 0, 'comparison' => 0],
            'duplicate_timestamp_groups' => [
                'current' => ['blood_pressure' => 0, 'blood_glucose' => 0],
                'comparison' => ['blood_pressure' => 0, 'blood_glucose' => 0],
            ],
            'incomplete_current_day' => null,
        ],
        'trends' => [
            'systolic' => $trend($includeComparison),
            'diastolic' => $trend($includeComparison),
            'pulse' => $trend($includeComparison),
            'blood_glucose' => $trend($includeComparison),
        ],
    ];

    $request = $builder->build($analytics);
    echo json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
}
