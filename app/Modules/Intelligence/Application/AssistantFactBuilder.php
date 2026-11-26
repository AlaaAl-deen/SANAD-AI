<?php

namespace App\Modules\Intelligence\Application;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Projects validated deterministic analytics into the minimized Python summary contract. */
final class AssistantFactBuilder
{
    private const MAX_FACTS = 10;

    private const UUID_PATTERN = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[1-8][0-9a-fA-F]{3}-[89aAbB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}$/D';

    private const DECIMAL_PATTERN = '/^-?(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,6})?$/D';

    private const STATUS_VALUES = ['complete', 'partial', 'insufficient_data'];

    private const METRICS = ['systolic', 'diastolic', 'pulse', 'blood_glucose'];

    /**
     * Transform the validated response returned by AnalyticsServiceClient.
     *
     * Facts are ordered as two counts, eligible current-period statistics,
     * then eligible requested trends. Supported quality metadata is lower priority and
     * is appended only if a future contract change leaves room under the ten-fact cap.
     *
     * @param  array<string, mixed>  $analytics  Validated server-generated AI-03 response
     * @return array<string, mixed> Python SummaryRequest payload
     */
    public function build(array $analytics): array
    {
        if (($analytics['contract_version'] ?? null) !== '1') {
            throw $this->invalidAnalytics();
        }
        $requestId = $this->string($analytics, 'request_id');
        if (preg_match(self::UUID_PATTERN, $requestId) !== 1) {
            throw $this->invalidAnalytics();
        }

        $analysis = $this->array($analytics, 'analysis');
        $period = $this->string($analysis, 'period');
        if (! in_array($period, ['7d', '30d', '90d', 'custom'], true)) {
            throw $this->invalidAnalytics();
        }
        $timezone = $this->string($analysis, 'timezone');
        if (! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
            && $timezone !== 'UTC') {
            throw $this->invalidAnalytics();
        }
        $asOf = $this->dateInTimezone($this->string($analysis, 'as_of'), $timezone);
        if (! array_key_exists('comparison_window', $analysis)) {
            throw $this->invalidAnalytics();
        }
        $comparisonWindow = $analysis['comparison_window'];
        if ($comparisonWindow !== null && ! is_array($comparisonWindow)) {
            throw $this->invalidAnalytics();
        }

        $status = $this->string($analytics, 'status');
        if (! in_array($status, self::STATUS_VALUES, true)) {
            throw $this->invalidAnalytics();
        }
        $summary = $this->array($analytics, 'summary');
        foreach (['blood_pressure', 'blood_glucose'] as $category) {
            if (! in_array($this->string($summary, $category), self::STATUS_VALUES, true)) {
                throw $this->invalidAnalytics();
            }
        }

        $metrics = $this->array($analytics, 'metrics');
        $pressure = $this->array($metrics, 'blood_pressure');
        $glucose = $this->array($metrics, 'blood_glucose');
        $this->literal($pressure, 'unit', 'mmHg');
        $this->literal($glucose, 'unit', 'mmol/L');

        $quality = $this->array($analytics, 'data_quality');
        $included = $this->array($quality, 'included');
        $currentIncluded = $this->array($included, 'current');
        $comparisonIncluded = $this->array($included, 'comparison');
        $nullPulse = $this->array($quality, 'null_pulse_count');
        $currentPulseNulls = $this->integer($nullPulse, 'current');
        $comparisonPulseNulls = $this->integer($nullPulse, 'comparison');
        $currentPressureCount = $this->integer($currentIncluded, 'blood_pressure');
        $comparisonPressureCount = $this->integer($comparisonIncluded, 'blood_pressure');
        if ($currentPulseNulls > $currentPressureCount || $comparisonPulseNulls > $comparisonPressureCount) {
            throw $this->invalidAnalytics();
        }

        $facts = [
            $this->countFact('bp_reading_count', $this->integer($pressure, 'reading_count')),
            $this->countFact('glucose_reading_count', $this->integer($glucose, 'reading_count')),
        ];

        foreach ([
            ['metric' => 'systolic', 'source' => $this->array($pressure, 'systolic'), 'unit' => 'mmHg', 'integer_bounds' => true],
            ['metric' => 'diastolic', 'source' => $this->array($pressure, 'diastolic'), 'unit' => 'mmHg', 'integer_bounds' => true],
            ['metric' => 'pulse', 'source' => $this->array($pressure, 'pulse'), 'unit' => 'bpm', 'integer_bounds' => true],
            ['metric' => 'blood_glucose', 'source' => $glucose, 'unit' => 'mmol/L', 'integer_bounds' => false],
        ] as $definition) {
            $statisticFact = $this->statisticFact(
                $definition['metric'],
                $definition['source'],
                $definition['unit'],
                $definition['integer_bounds'],
            );
            if ($statisticFact !== null) {
                $facts[] = $statisticFact;
            }
        }

        $trends = $this->array($analytics, 'trends');
        foreach (self::METRICS as $metric) {
            $metricTrend = $this->array($trends, $metric);
            $currentCount = match ($metric) {
                'systolic', 'diastolic' => $currentPressureCount,
                'pulse' => $currentPressureCount - $currentPulseNulls,
                'blood_glucose' => $this->integer($currentIncluded, 'blood_glucose'),
            };
            $comparisonCount = match ($metric) {
                'systolic', 'diastolic' => $comparisonPressureCount,
                'pulse' => $comparisonPressureCount - $comparisonPulseNulls,
                'blood_glucose' => $this->integer($comparisonIncluded, 'blood_glucose'),
            };
            $trendFact = $this->trendFact($metric, $metricTrend, $currentCount, $comparisonCount, $comparisonWindow !== null);
            if ($trendFact !== null) {
                $facts[] = $trendFact;
            }
        }

        $qualityFact = $this->qualityFact($quality, $summary);
        $candidates = $qualityFact === null ? $facts : [...$facts, $qualityFact];

        // Explicit priority: counts, eligible aggregate statistics, complete trends,
        // then supported quality metadata. The fixed order makes any overflow predictable.
        $selected = array_slice($candidates, 0, self::MAX_FACTS);
        $selected = $this->assignFactIds($selected, $requestId);

        return [
            'request_id' => $requestId,
            'request_type' => 'summary',
            'language' => 'ar',
            'context' => ['period' => $period, 'timezone' => $timezone, 'as_of' => $asOf],
            'facts' => $selected,
        ];
    }

    private function countFact(string $metric, int $value): array
    {
        return [
            'fact_type' => 'reading_count',
            'value' => ['kind' => 'count', 'metric' => $metric, 'value' => $value],
        ];
    }

    private function statisticFact(string $metric, array $source, string $unit, bool $integerBounds): ?array
    {
        $readingCount = $this->integer($source, 'reading_count');
        $mean = $this->nullableDecimal($source, 'mean');
        $minimum = $this->nullableAggregate($source, 'minimum', $integerBounds);
        $maximum = $this->nullableAggregate($source, 'maximum', $integerBounds);

        $present = count(array_filter([$mean, $minimum, $maximum], static fn ($v): bool => $v !== null));
        if ($readingCount < 2 || $present === 0) {
            return null;
        }
        $status = $present === 3 ? 'complete' : 'partial';

        return [
            'fact_type' => 'statistic',
            'value' => [
                'kind' => 'statistic', 'metric' => $metric, 'status' => $status,
                'reading_count' => $readingCount, 'mean' => $mean, 'minimum' => $minimum, 'maximum' => $maximum,
            ],
            'unit' => $unit,
        ];
    }

    private function trendFact(string $metric, array $source, int $currentCount, int $comparisonCount, bool $comparisonRequested): ?array
    {
        $status = $this->string($source, 'status');
        if (! in_array($status, ['complete', 'insufficient_data', 'not_requested'], true)
            || ($comparisonRequested && $status === 'not_requested')
            || (! $comparisonRequested && $status !== 'not_requested')) {
            throw $this->invalidAnalytics();
        }

        $delta = $this->nullableSignedDecimal($source, 'delta');
        $percentDelta = $this->nullableSignedDecimal($source, 'percent_delta');
        if (! array_key_exists('direction', $source)) {
            throw $this->invalidAnalytics();
        }
        $direction = $source['direction'];
        if ($status === 'complete') {
            if ($delta === null || ! in_array($direction, ['higher', 'lower', 'unchanged'], true)
                || $currentCount < 2 || $comparisonCount < 2) {
                throw $this->invalidAnalytics();
            }
            $direction = ['higher' => 'increasing', 'lower' => 'decreasing', 'unchanged' => 'stable'][$direction];
        } elseif ($delta !== null || $percentDelta !== null || $direction !== null) {
            throw $this->invalidAnalytics();
        }

        if ($status !== 'complete') {
            return null;
        }

        $unit = match ($metric) {
            'systolic', 'diastolic' => 'mmHg',
            'pulse' => 'bpm',
            'blood_glucose' => 'mmol/L',
        };

        return [
            'fact_type' => 'trend',
            'value' => [
                'kind' => 'trend', 'metric' => $metric, 'status' => $status,
                'direction' => $direction, 'delta' => $delta, 'percent_delta' => null,
                'current_count' => $currentCount, 'comparison_count' => $comparisonCount,
            ],
            'unit' => $unit,
        ];
    }

    private function qualityFact(array $quality, array $summary): ?array
    {
        $warnings = [];
        if (! array_key_exists('incomplete_current_day', $quality)) {
            throw $this->invalidAnalytics();
        }
        if ($quality['incomplete_current_day'] !== null) {
            $warnings[] = 'incomplete_current_day';
        }

        $duplicates = $this->array($quality, 'duplicate_timestamp_groups');
        foreach (['current', 'comparison'] as $window) {
            $windowDuplicates = $this->array($duplicates, $window);
            if ($this->integer($windowDuplicates, 'blood_pressure') > 0
                || $this->integer($windowDuplicates, 'blood_glucose') > 0) {
                $warnings[] = 'duplicate_timestamps';
                break;
            }
        }

        if ($summary['blood_pressure'] === 'insufficient_data'
            || $summary['blood_glucose'] === 'insufficient_data') {
            $warnings[] = 'insufficient_data';
        }

        $warnings = array_values(array_unique($warnings));
        if ($warnings === []) {
            return null;
        }

        return [
            'fact_type' => 'quality',
            'value' => [
                'kind' => 'quality', 'fully_missing_days' => [], 'partial_coverage_days' => [],
                'warnings' => $warnings,
            ],
        ];
    }

    private function assignFactIds(array $facts, string $requestId): array
    {
        $ids = [];
        foreach ($facts as $index => $fact) {
            $token = substr(hash('sha256', $requestId.':'.$index), 0, 8);
            $factId = 'f_'.$token;
            if (isset($ids[$factId])) {
                throw $this->invalidAnalytics();
            }
            $ids[$factId] = true;
            $facts[$index] = ['fact_id' => $factId, ...$fact];
        }

        return $facts;
    }

    private function dateInTimezone(string $value, string $timezone): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|\+00:00|-00:00)$/D', $value) !== 1) {
            throw $this->invalidAnalytics();
        }
        try {
            $date = new DateTimeImmutable($value);
            if ($date->getOffset() !== 0) {
                throw $this->invalidAnalytics();
            }

            return $date->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
        } catch (\Throwable $exception) {
            throw $this->invalidAnalytics();
        }
    }

    private function nullableAggregate(array $source, string $key, bool $integer): ?string
    {
        if (! array_key_exists($key, $source)) {
            throw $this->invalidAnalytics();
        }
        $value = $source[$key];
        if ($value === null) {
            return null;
        }
        if ($integer) {
            if (! is_int($value)) {
                throw $this->invalidAnalytics();
            }

            return (string) $value;
        }
        if (! is_string($value) || preg_match(self::DECIMAL_PATTERN, $value) !== 1) {
            throw $this->invalidAnalytics();
        }

        return $value;
    }

    private function nullableDecimal(array $source, string $key): ?string
    {
        if (! array_key_exists($key, $source)) {
            throw $this->invalidAnalytics();
        }
        $value = $source[$key];
        if ($value !== null && (! is_string($value) || preg_match(self::DECIMAL_PATTERN, $value) !== 1)) {
            throw $this->invalidAnalytics();
        }

        return $value;
    }

    private function nullableSignedDecimal(array $source, string $key): ?string
    {
        if (! array_key_exists($key, $source)) {
            throw $this->invalidAnalytics();
        }
        $value = $source[$key];
        if ($value !== null && (! is_string($value) || preg_match(self::DECIMAL_PATTERN, $value) !== 1)) {
            throw $this->invalidAnalytics();
        }

        return $value;
    }

    private function array(array $source, string $key): array
    {
        if (! isset($source[$key]) || ! is_array($source[$key])) {
            throw $this->invalidAnalytics();
        }

        return $source[$key];
    }

    private function string(array $source, string $key): string
    {
        if (! isset($source[$key]) || ! is_string($source[$key]) || $source[$key] === '') {
            throw $this->invalidAnalytics();
        }

        return $source[$key];
    }

    private function integer(array $source, string $key): int
    {
        if (! array_key_exists($key, $source) || ! is_int($source[$key]) || $source[$key] < 0 || $source[$key] > 1_000_000) {
            throw $this->invalidAnalytics();
        }

        return $source[$key];
    }

    private function literal(array $source, string $key, string $expected): void
    {
        if (($source[$key] ?? null) !== $expected) {
            throw $this->invalidAnalytics();
        }
    }

    private function invalidAnalytics(): InvalidArgumentException
    {
        return new InvalidArgumentException('Validated analytics response is invalid for assistant summary generation.');
    }
}
