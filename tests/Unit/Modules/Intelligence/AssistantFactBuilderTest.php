<?php

namespace Tests\Unit\Modules\Intelligence;

use App\Modules\Intelligence\Application\AssistantFactBuilder;
use InvalidArgumentException;
use Tests\TestCase;

class AssistantFactBuilderTest extends TestCase
{
    private const REQUEST_ID = 'b645fbe5-093d-4aab-ae4b-d680035f12ac';

    public function test_builds_exact_summary_request_with_allowlisted_metrics_and_context(): void
    {
        $analytics = $this->analytics();
        $analytics['time_series'] = ['blood_pressure' => [['raw' => 'ignored']], 'blood_glucose' => []];
        $analytics['data_quality']['warnings'] = ['arbitrary AI-03 warning text must not pass through'];
        $analytics['patient_id'] = 934;
        $analytics['raw_readings'] = [['systolic' => 180]];

        $request = app(AssistantFactBuilder::class)->build($analytics);

        $this->assertSame(['request_id', 'request_type', 'language', 'context', 'facts'], array_keys($request));
        $this->assertSame(self::REQUEST_ID, $request['request_id']);
        $this->assertSame('summary', $request['request_type']);
        $this->assertSame('ar', $request['language']);
        $this->assertSame([
            'period' => '7d',
            'timezone' => 'Asia/Riyadh',
            'as_of' => '2026-11-25',
        ], $request['context']);
        $this->assertCount(10, $request['facts']);
        $this->assertSame([
            'bp_reading_count', 'glucose_reading_count',
            'systolic', 'diastolic', 'pulse', 'blood_glucose',
            'systolic', 'diastolic', 'pulse', 'blood_glucose',
        ], array_map(static fn (array $fact): string => $fact['value']['metric'], $request['facts']));
        $this->assertSame('mmHg', $request['facts'][2]['unit']);
        $this->assertSame('mmHg', $request['facts'][3]['unit']);
        $this->assertSame('bpm', $request['facts'][4]['unit']);
        $this->assertSame('mmol/L', $request['facts'][5]['unit']);
        $this->assertSame('increasing', $request['facts'][6]['value']['direction']);
        $this->assertSame('decreasing', $request['facts'][7]['value']['direction']);
        $this->assertSame('stable', $request['facts'][8]['value']['direction']);
        $this->assertSame('increasing', $request['facts'][9]['value']['direction']);
        $this->assertSame('complete', $request['facts'][6]['value']['status']);
        $this->assertSame([2, 2], [$request['facts'][6]['value']['current_count'], $request['facts'][6]['value']['comparison_count']]);

        $factIds = array_column($request['facts'], 'fact_id');
        $this->assertCount(10, array_unique($factIds));
        foreach ($factIds as $factId) {
            $this->assertMatchesRegularExpression('/^f_[0-9a-f]{8}$/D', $factId);
        }

        $serialized = json_encode($request, JSON_THROW_ON_ERROR);
        foreach (['patient_id', 'raw_readings', 'time_series', 'arbitrary AI-03 warning text', 'question', 'conversation_history'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $serialized);
        }
        $this->assertStringNotContainsString('180', $serialized);
    }

    public function test_preserves_zero_counts_and_null_statistics_without_turning_them_into_zero(): void
    {
        $analytics = $this->analytics();
        $analytics['status'] = 'insufficient_data';
        $analytics['summary'] = ['blood_pressure' => 'insufficient_data', 'blood_glucose' => 'insufficient_data'];
        $analytics['metrics']['blood_pressure']['reading_count'] = 0;
        $analytics['metrics']['blood_glucose']['reading_count'] = 0;
        foreach (['systolic', 'diastolic', 'pulse'] as $metric) {
            $analytics['metrics']['blood_pressure'][$metric] = $this->integerStatistic(0, null, null, null);
        }
        $analytics['metrics']['blood_glucose'] = array_replace(
            $analytics['metrics']['blood_glucose'],
            $this->decimalStatistic(0, null, null, null),
        );
        $analytics['analysis']['comparison_window'] = null;
        $analytics['trends'] = array_fill_keys(['systolic', 'diastolic', 'pulse', 'blood_glucose'], $this->trend('not_requested'));
        $analytics['data_quality']['included'] = [
            'current' => ['blood_pressure' => 0, 'blood_glucose' => 0],
            'comparison' => ['blood_pressure' => 0, 'blood_glucose' => 0],
        ];

        $facts = app(AssistantFactBuilder::class)->build($analytics)['facts'];

        $this->assertSame(0, $facts[0]['value']['value']);
        $this->assertSame(0, $facts[1]['value']['value']);
        $this->assertSame(['reading_count', 'reading_count', 'quality'], array_column($facts, 'fact_type'));
        $this->assertSame(['insufficient_data'], $facts[2]['value']['warnings']);
    }

    public function test_one_reading_keeps_counts_and_omits_numeric_statistics(): void
    {
        $analytics = $this->analytics();
        $analytics['metrics']['blood_pressure']['reading_count'] = 1;
        $analytics['metrics']['blood_glucose']['reading_count'] = 1;
        $analytics['status'] = 'partial';
        $analytics['summary'] = ['blood_pressure' => 'partial', 'blood_glucose' => 'partial'];
        $analytics['data_quality']['included']['current'] = ['blood_pressure' => 1, 'blood_glucose' => 1];
        foreach (['systolic', 'diastolic', 'pulse', 'blood_glucose'] as $metric) {
            $analytics['trends'][$metric] = $this->trend('insufficient_data');
        }
        foreach (['systolic', 'diastolic', 'pulse'] as $metric) {
            $analytics['metrics']['blood_pressure'][$metric] = $this->integerStatistic(1, '120.00', 120, 120);
        }
        $analytics['metrics']['blood_glucose'] = array_replace(
            $analytics['metrics']['blood_glucose'],
            $this->decimalStatistic(1, '5.50', '5.50', '5.50'),
        );

        $facts = app(AssistantFactBuilder::class)->build($analytics)['facts'];

        $this->assertSame(1, $facts[0]['value']['value']);
        $this->assertSame(1, $facts[1]['value']['value']);
        $this->assertNotContains('statistic', array_column($facts, 'fact_type'));
        $this->assertCount(0, array_filter($facts, static fn (array $fact): bool => $fact['fact_type'] === 'trend'));
    }

    public function test_statistic_mapping_uses_source_aggregates_and_metric_specific_units(): void
    {
        $facts = app(AssistantFactBuilder::class)->build($this->analytics())['facts'];

        $this->assertSame(['120.00', '120', '130'], [
            $facts[2]['value']['mean'], $facts[2]['value']['minimum'], $facts[2]['value']['maximum'],
        ]);
        $this->assertSame(['70.00', '60', '80'], [
            $facts[4]['value']['mean'], $facts[4]['value']['minimum'], $facts[4]['value']['maximum'],
        ]);
        $this->assertSame(['5.50', '4.00', '7.00'], [
            $facts[5]['value']['mean'], $facts[5]['value']['minimum'], $facts[5]['value']['maximum'],
        ]);
    }

    public function test_requested_insufficient_trend_and_unrequested_trends_are_omitted(): void
    {
        $analytics = $this->analytics();
        $analytics['trends']['systolic'] = $this->trend('insufficient_data');
        $analytics['trends']['systolic']['delta'] = null;
        $analytics['trends']['systolic']['percent_delta'] = null;
        $analytics['trends']['systolic']['direction'] = null;
        $analytics['status'] = 'partial';
        $analytics['summary']['blood_pressure'] = 'partial';

        $facts = app(AssistantFactBuilder::class)->build($analytics)['facts'];

        $systolicTrends = array_filter(
            $facts,
            static fn (array $fact): bool => $fact['fact_type'] === 'trend' && $fact['value']['metric'] === 'systolic',
        );
        $this->assertSame([], array_values($systolicTrends));
        $this->assertCount(3, array_filter($facts, static fn (array $fact): bool => $fact['fact_type'] === 'trend'));

        $analytics = $this->analytics();
        $analytics['analysis']['comparison_window'] = null;
        foreach (['systolic', 'diastolic', 'pulse', 'blood_glucose'] as $metric) {
            $analytics['trends'][$metric] = $this->trend('not_requested');
        }
        $withoutComparison = app(AssistantFactBuilder::class)->build($analytics)['facts'];
        $this->assertNotContains('trend', array_column($withoutComparison, 'fact_type'));
        $this->assertCount(6, $withoutComparison);
    }

    public function test_trend_counts_use_included_counts_and_subtract_null_pulse_values(): void
    {
        $analytics = $this->analytics();
        $analytics['data_quality']['included']['current'] = ['blood_pressure' => 5, 'blood_glucose' => 4];
        $analytics['data_quality']['included']['comparison'] = ['blood_pressure' => 4, 'blood_glucose' => 3];
        $analytics['data_quality']['null_pulse_count'] = ['current' => 2, 'comparison' => 1];
        $analytics['metrics']['blood_pressure']['reading_count'] = 5;
        $analytics['metrics']['blood_pressure']['systolic']['reading_count'] = 5;
        $analytics['metrics']['blood_pressure']['diastolic']['reading_count'] = 5;
        $analytics['metrics']['blood_pressure']['pulse']['reading_count'] = 3;
        $analytics['metrics']['blood_glucose']['reading_count'] = 4;
        $analytics['metrics']['blood_glucose']['by_context']['unspecified']['reading_count'] = 4;

        $facts = app(AssistantFactBuilder::class)->build($analytics)['facts'];

        $this->assertSame([3, 3], [$facts[8]['value']['current_count'], $facts[8]['value']['comparison_count']]);
        $this->assertSame([4, 3], [$facts[9]['value']['current_count'], $facts[9]['value']['comparison_count']]);
    }

    public function test_complete_trend_requires_valid_sample_counts_and_ai03_complete_status(): void
    {
        $analytics = $this->analytics();
        $analytics['data_quality']['included']['current']['blood_pressure'] = 1;

        $this->assertInvalidAnalytics($analytics);

        $analytics = $this->analytics();
        $analytics['trends']['systolic'] = $this->trend('insufficient_data');
        $analytics['trends']['systolic']['delta'] = null;
        $analytics['trends']['systolic']['percent_delta'] = null;
        $analytics['trends']['systolic']['direction'] = null;
        $analytics['data_quality']['included']['current']['blood_pressure'] = 2;
        $analytics['data_quality']['included']['comparison']['blood_pressure'] = 2;
        $analytics['status'] = 'partial';
        $analytics['summary']['blood_pressure'] = 'partial';

        $facts = app(AssistantFactBuilder::class)->build($analytics)['facts'];
        $this->assertNotContains('systolic', array_map(
            static fn (array $fact): ?string => $fact['fact_type'] === 'trend' ? $fact['value']['metric'] : null,
            $facts,
        ));
    }

    public function test_inconsistent_comparison_window_and_trend_status_are_rejected(): void
    {
        $analytics = $this->analytics();
        $analytics['analysis']['comparison_window'] = null;
        $this->assertInvalidAnalytics($analytics);

        $analytics = $this->analytics();
        $analytics['trends']['systolic'] = $this->trend('not_requested');
        $this->assertInvalidAnalytics($analytics);
    }

    public function test_invalid_request_id_and_missing_required_fields_fail_safely(): void
    {
        $analytics = $this->analytics();
        $analytics['request_id'] = 'patient-123';
        $this->assertInvalidAnalytics($analytics);

        $analytics = $this->analytics();
        unset($analytics['metrics']['blood_pressure']['systolic']['mean']);
        $this->assertInvalidAnalytics($analytics);

        $analytics = $this->analytics();
        unset($analytics['data_quality']['null_pulse_count']['comparison']);
        $this->assertInvalidAnalytics($analytics);
    }

    public function test_quality_candidate_is_lower_priority_than_the_ten_core_facts(): void
    {
        $analytics = $this->analytics();
        $analytics['data_quality']['incomplete_current_day'] = [
            'date' => '2026-11-25', 'cutoff_utc' => '2026-11-25T12:00:00Z',
            'blood_pressure_readings' => 2, 'blood_glucose_readings' => 2,
        ];
        $analytics['data_quality']['duplicate_timestamp_groups']['current']['blood_pressure'] = 1;
        $analytics['data_quality']['warnings'] = ['untrusted warning string'];

        $request = app(AssistantFactBuilder::class)->build($analytics);

        $this->assertCount(10, $request['facts']);
        $this->assertSame('systolic', $request['facts'][6]['value']['metric']);
        $this->assertNotContains('quality', array_column($request['facts'], 'fact_type'));
        $this->assertSame($request, app(AssistantFactBuilder::class)->build($analytics));
    }

    private function assertInvalidAnalytics(array $analytics): void
    {
        try {
            app(AssistantFactBuilder::class)->build($analytics);
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'Validated analytics response is invalid for assistant summary generation.',
                $exception->getMessage(),
            );

            return;
        }

        $this->fail('Expected invalid analytics response to be rejected.');
    }

    private function analytics(): array
    {
        $completeTrend = $this->trend('complete');
        return [
            'contract_version' => '1',
            'algorithm_version' => '1.0.0',
            'request_id' => self::REQUEST_ID,
            'status' => 'complete',
            'analysis' => [
                'period' => '7d', 'timezone' => 'Asia/Riyadh', 'as_of' => '2026-11-25T12:00:00Z',
                'current_window' => ['start_utc' => '2026-11-19T00:00:00Z', 'end_utc' => '2026-11-25T12:00:00Z'],
                'comparison_window' => ['start_utc' => '2026-11-12T00:00:00Z', 'end_utc' => '2026-11-19T00:00:00Z'],
            ],
            'summary' => ['blood_pressure' => 'complete', 'blood_glucose' => 'complete'],
            'metrics' => [
                'blood_pressure' => [
                    'reading_count' => 2, 'unit' => 'mmHg',
                    'systolic' => $this->integerStatistic(2, '120.00', 120, 130),
                    'diastolic' => $this->integerStatistic(2, '80.00', 70, 90),
                    'pulse' => $this->integerStatistic(2, '70.00', 60, 80),
                ],
                'blood_glucose' => [
                    'reading_count' => 2, 'unit' => 'mmol/L',
                    'mean' => '5.50', 'minimum' => '4.00', 'maximum' => '7.00',
                    'by_context' => [
                        'fasting' => $this->decimalStatistic(0, null, null, null),
                        'after_meal' => $this->decimalStatistic(0, null, null, null),
                        'random' => $this->decimalStatistic(0, null, null, null),
                        'unspecified' => $this->decimalStatistic(2, '5.50', '4.00', '7.00'),
                    ],
                ],
            ],
            'time_series' => ['blood_pressure' => [], 'blood_glucose' => []],
            'trends' => [
                'systolic' => array_replace($completeTrend, ['direction' => 'higher', 'delta' => '1.00']),
                'diastolic' => array_replace($completeTrend, ['direction' => 'lower', 'delta' => '-1.00']),
                'pulse' => array_replace($completeTrend, ['direction' => 'unchanged', 'delta' => '0.00']),
                'blood_glucose' => array_replace($completeTrend, ['direction' => 'higher', 'delta' => '0.50']),
            ],
            'data_quality' => [
                'included' => [
                    'current' => ['blood_pressure' => 2, 'blood_glucose' => 2],
                    'comparison' => ['blood_pressure' => 2, 'blood_glucose' => 2],
                ],
                'null_pulse_count' => ['current' => 0, 'comparison' => 0],
                'duplicate_timestamp_groups' => [
                    'current' => ['blood_pressure' => 0, 'blood_glucose' => 0],
                    'comparison' => ['blood_pressure' => 0, 'blood_glucose' => 0],
                ],
                'incomplete_current_day' => null,
                'warnings' => [],
            ],
            'limitations' => [],
        ];
    }

    private function trend(string $status): array
    {
        return [
            'status' => $status,
            'delta' => $status === 'complete' ? '1.00' : null,
            'percent_delta' => $status === 'complete' ? '2.50' : null,
            'direction' => $status === 'complete' ? 'higher' : null,
        ];
    }

    private function integerStatistic(int $count, ?string $mean, ?int $minimum, ?int $maximum): array
    {
        return ['reading_count' => $count, 'mean' => $mean, 'minimum' => $minimum, 'maximum' => $maximum];
    }

    private function decimalStatistic(int $count, ?string $mean, ?string $minimum, ?string $maximum): array
    {
        return ['reading_count' => $count, 'mean' => $mean, 'minimum' => $minimum, 'maximum' => $maximum];
    }
}
