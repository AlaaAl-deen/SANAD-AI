<?php

namespace App\Modules\Intelligence\Services;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** Strictly validates the V2 response against this exact request and ref map. */
final class AnalyticsV2ResponseValidator
{
    private const METRICS = ['blood_glucose', 'blood_pressure'];
    private const OPERATIONS = ['aggregate', 'extrema', 'daily_series', 'missing_days', 'comparison'];
    private const STATUSES = ['completed', 'no_data', 'insufficient_data', 'partial', 'unsupported', 'failed'];

    /** @param array<string, mixed> $request @param array<string, mixed> $sourceMap */
    public function validate(mixed $response, array $request, array $sourceMap): array
    {
        $top = $this->object($response, ['contract_version', 'algorithm_version', 'request_id', 'status', 'results']);
        $this->literal($top['contract_version'], '2');
        $this->string($top['algorithm_version'], 1, 128);
        $this->literal($top['request_id'], $request['request_id'] ?? null);
        if (! is_string($top['request_id']) || ! $this->uuid($top['request_id'])) {
            $this->invalid();
        }
        $this->oneOf($top['status'], ['completed', 'partial', 'failed']);

        $requestOperations = $this->list($request['operations'] ?? null);
        $requestPeriods = $this->periodMap($request['periods'] ?? null);
        $results = $this->list($top['results']);
        if (count($results) !== count($requestOperations)) {
            $this->invalid();
        }
        $operationsById = [];
        foreach ($requestOperations as $operation) {
            if (! is_array($operation) || ! is_string($operation['operation_id'] ?? null)
                || isset($operationsById[$operation['operation_id']])) {
                $this->invalid();
            }
            $operationsById[$operation['operation_id']] = $operation;
        }

        $seen = [];
        $failureCount = 0;
        $mappedResults = [];
        foreach ($results as $result) {
            $entry = $this->object($result, ['operation_id', 'operation', 'metric', 'periods', 'status', 'data', 'error']);
            $id = $this->string($entry['operation_id'], 1, 64);
            if (isset($seen[$id]) || ! isset($operationsById[$id])) {
                $this->invalid();
            }
            $seen[$id] = true;
            $expected = $operationsById[$id];
            $this->literal($entry['operation'], $expected['operation'] ?? null);
            $this->literal($entry['metric'], $expected['metric'] ?? null);
            if (! in_array($entry['operation'], self::OPERATIONS, true)
                || ! in_array($entry['metric'], self::METRICS, true)) {
                $this->invalid();
            }
            $expectedPeriodIds = $entry['operation'] === 'comparison'
                ? [$expected['baseline_period_id'] ?? null, $expected['comparison_period_id'] ?? null]
                : [$expected['period_id'] ?? null];
            $this->validatePeriodIdentities($entry['periods'], $expectedPeriodIds, $requestPeriods, $request['as_of'] ?? null);
            $status = $this->oneOf($entry['status'], self::STATUSES);
            if (in_array($status, ['failed', 'unsupported'], true)) {
                $failureCount++;
                if ($entry['data'] !== null) {
                    $this->invalid();
                }
                $error = $this->object($entry['error'], ['code', 'message']);
                $this->oneOf($error['code'], $status === 'unsupported'
                    ? ['unsupported_operation'] : ['calculation_failed']);
                $this->string($error['message'], 1, 256);
                $data = null;
            } else {
                if ($entry['error'] !== null) {
                    $this->invalid();
                }
                $data = $this->validateData($entry['data'], $entry['operation'], $entry['metric'], $expectedPeriodIds, $sourceMap);
                $this->validateStatusData($status, $entry['operation'], $data);
            }
            $mappedResults[] = [
                'operation_id' => $id,
                'operation' => $entry['operation'],
                'metric' => $entry['metric'],
                'periods' => $this->toArrayList($entry['periods']),
                'status' => $status,
                'data' => $data,
                'error' => $entry['error'] === null ? null : get_object_vars($entry['error']),
            ];
        }
        if (count($seen) !== count($operationsById)) {
            $this->invalid();
        }
        $expectedOverall = $failureCount === 0 ? 'completed'
            : ($failureCount === count($results) ? 'failed' : 'partial');
        $this->literal($top['status'], $expectedOverall);

        return [
            'contract_version' => '2',
            'algorithm_version' => $top['algorithm_version'],
            'request_id' => $top['request_id'],
            'status' => $top['status'],
            'results' => $mappedResults,
        ];
    }

    private function validateData(mixed $value, string $operation, string $metric, array $periodIds, array $sourceMap): array
    {
        $kind = $operation;
        $data = match ($operation) {
            'aggregate' => $this->aggregate($value, $metric, $periodIds[0]),
            'extrema' => $this->extrema($value, $metric, $periodIds[0], $sourceMap),
            'daily_series' => $this->dailySeries($value, $metric, $periodIds[0]),
            'missing_days' => $this->missingDays($value, $metric, $periodIds[0]),
            'comparison' => $this->comparison($value, $metric, $periodIds),
            default => $this->invalid(),
        };
        if (($data['kind'] ?? null) !== $kind) {
            $this->invalid();
        }
        return $data;
    }

    private function validateStatusData(string $status, string $operation, array $data): void
    {
        if ($status === 'no_data') {
            if ($operation === 'aggregate') {
                if ($data['reading_count'] !== 0) $this->invalid();
                $stats = $data['glucose'] ?? $data['blood_pressure'];
                if (isset($data['glucose'])) {
                    foreach (['mean', 'minimum', 'maximum'] as $key) if ($stats[$key] !== null) $this->invalid();
                } else {
                    foreach (['systolic', 'diastolic', 'pulse'] as $component) {
                        if ($stats[$component]['reading_count'] !== 0) $this->invalid();
                        foreach (['mean', 'minimum', 'maximum'] as $key) if ($stats[$component][$key] !== null) $this->invalid();
                    }
                }
            } elseif ($operation === 'extrema') {
                if ($data['source_reading_count'] !== 0) $this->invalid();
                $values = $data['blood_pressure'] ?? ['minimum'=>$data['glucose_minimum'],'maximum'=>$data['glucose_maximum']];
                foreach ($values as $value) if ($value !== null) $this->invalid();
            } elseif ($operation === 'comparison') {
                if ($data['baseline']['reading_count'] > 0 && $data['comparison']['reading_count'] > 0) $this->invalid();
                foreach (['blood_glucose_change','systolic_change','diastolic_change','pulse_change'] as $key) {
                    if ($data[$key] !== null) $this->invalid();
                }
            } elseif ($operation === 'missing_days') {
                if ($data['fully_missing_days'] !== []) $this->invalid();
            }
        }
        if ($status === 'insufficient_data' && $operation === 'comparison') {
            if ($data['baseline']['reading_count'] === 0 || $data['comparison']['reading_count'] === 0) $this->invalid();
            $changes = array_filter([
                $data['blood_glucose_change'], $data['systolic_change'],
                $data['diastolic_change'], $data['pulse_change'],
            ]);
            if (! array_filter($changes, static fn (array $change): bool => $change['status'] === 'insufficient_data')) $this->invalid();
        }
    }

    private function aggregate(mixed $value, string $metric, string $periodId): array
    {
        $data = $this->object($value, ['kind', 'metric', 'period_id', 'reading_count', 'unit', 'glucose', 'blood_pressure']);
        $this->literal($data['kind'], 'aggregate');
        $this->literal($data['metric'], $metric);
        $this->literal($data['period_id'], $periodId);
        $count = $this->integer($data['reading_count'], 0, 40_000);
        if ($metric === 'blood_glucose') {
            $this->literal($data['unit'], 'mmol/L');
            if ($data['blood_pressure'] !== null) $this->invalid();
            $stats = $this->glucoseStats($data['glucose']);
            if ($stats['reading_count'] !== $count) $this->invalid();
            $data['glucose'] = $stats;
        } else {
            $this->literal($data['unit'], 'mmHg');
            if ($data['glucose'] !== null) $this->invalid();
            $stats = $this->pressureStats($data['blood_pressure']);
            if ($stats['reading_count'] !== $count) $this->invalid();
            $data['blood_pressure'] = $stats;
        }
        return $data;
    }

    private function glucoseStats(mixed $value): array
    {
        $stats = $this->object($value, ['reading_count', 'mean', 'minimum', 'maximum']);
        $this->integer($stats['reading_count'], 0, 40_000);
        foreach (['mean', 'minimum', 'maximum'] as $field) $this->nullableDecimal($stats[$field], false);
        return $stats;
    }

    private function integerStats(mixed $value): array
    {
        $stats = $this->object($value, ['reading_count', 'mean', 'minimum', 'maximum']);
        $this->integer($stats['reading_count'], 0, 40_000);
        $this->nullableDecimal($stats['mean'], false);
        foreach (['minimum', 'maximum'] as $field) {
            if ($stats[$field] !== null) $this->integer($stats[$field], 1, 65_535);
        }
        return $stats;
    }

    private function pressureStats(mixed $value): array
    {
        $stats = $this->object($value, ['reading_count', 'unit', 'systolic', 'diastolic', 'pulse']);
        $this->integer($stats['reading_count'], 0, 40_000);
        $this->literal($stats['unit'], 'mmHg');
        foreach (['systolic', 'diastolic', 'pulse'] as $field) $stats[$field] = $this->integerStats($stats[$field]);
        if ($stats['systolic']['reading_count'] !== $stats['reading_count']
            || $stats['diastolic']['reading_count'] !== $stats['reading_count']) $this->invalid();
        return $stats;
    }

    private function extrema(mixed $value, string $metric, string $periodId, array $sourceMap): array
    {
        $data = $this->object($value, ['kind', 'metric', 'period_id', 'source_reading_count', 'glucose_minimum', 'glucose_maximum', 'blood_pressure']);
        $this->literal($data['kind'], 'extrema'); $this->literal($data['metric'], $metric); $this->literal($data['period_id'], $periodId);
        $this->integer($data['source_reading_count'], 0, 40_000);
        if ($metric === 'blood_glucose') {
            if ($data['blood_pressure'] !== null) $this->invalid();
            foreach (['glucose_minimum', 'glucose_maximum'] as $field) {
                if ($data[$field] !== null) $data[$field] = $this->extremum($data[$field], true, $sourceMap);
            }
        } else {
            if ($data['glucose_minimum'] !== null || $data['glucose_maximum'] !== null) $this->invalid();
            $bp = $this->object($data['blood_pressure'], [
                'systolic_minimum', 'systolic_maximum', 'diastolic_minimum', 'diastolic_maximum', 'pulse_minimum', 'pulse_maximum',
            ]);
            foreach (array_keys($bp) as $field) {
                if ($bp[$field] !== null) {
                    $component = substr($field, 0, strrpos($field, '_'));
                    $bp[$field] = $this->extremum($bp[$field], false, $sourceMap, 'blood_pressure', $component);
                }
            }
            $data['blood_pressure'] = $bp;
        }
        return $data;
    }

    private function extremum(mixed $value, bool $decimal, array $sourceMap, string $metric = 'blood_glucose', ?string $component = null): array
    {
        $item = $this->object($value, ['value', 'measured_at', 'source_ref']);
        if ($decimal) $this->nullableDecimal($item['value'], false);
        else $this->integer($item['value'], 1, 65_535);
        $this->utcTimestamp($item['measured_at']);
        $ref = $this->string($item['source_ref'], 16, 128);
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $ref) !== 1 || ! array_key_exists($ref, $sourceMap)) $this->invalid();
        $source = $sourceMap[$ref];
        if (! is_array($source) || ($source['metric'] ?? null) !== $metric
            || ! $this->sameInstant($item['measured_at'], $source['measured_at'] ?? null)) $this->invalid();
        if ($metric === 'blood_pressure') {
            if (! is_string($component) || ! is_int($source[$component] ?? null) || $item['value'] !== $source[$component]) $this->invalid();
        } else {
            if (! is_string($source['value'] ?? null) || ! in_array($source['unit'] ?? null, ['mg/dL','mmol/L'], true)) $this->invalid();
            if ($this->canonicalGlucose($source['value'], $source['unit']) !== $item['value']) $this->invalid();
        }
        return $item;
    }

    private function canonicalGlucose(string $value, string $unit): string
    {
        $parts = explode('.', $value, 2);
        $scale = isset($parts[1]) ? strlen($parts[1]) : 0;
        $digits = ltrim($parts[0].($parts[1] ?? ''), '0');
        $raw = (int) ($digits === '' ? '0' : $digits);
        $denominator = $unit === 'mg/dL' ? 100 * (10 ** $scale) : 10 ** $scale;
        $numerator = $unit === 'mg/dL' ? $raw * 555 : $raw * 100;
        $cents = intdiv($numerator, $denominator);
        $remainder = $numerator % $denominator;
        $twiceRemainder = $remainder * 2;
        if ($twiceRemainder > $denominator
            || ($twiceRemainder === $denominator && $cents % 2 !== 0)) {
            $cents++;
        }

        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private function sameInstant(string $left, mixed $right): bool
    {
        if (! is_string($right)) return false;
        try { return (new DateTimeImmutable($left))->format('U.u') === (new DateTimeImmutable($right))->format('U.u'); }
        catch (\Throwable) { return false; }
    }

    private function dailySeries(mixed $value, string $metric, string $periodId): array
    {
        $data = $this->object($value, ['kind', 'metric', 'period_id', 'glucose_days', 'blood_pressure_days']);
        $this->literal($data['kind'], 'daily_series'); $this->literal($data['metric'], $metric); $this->literal($data['period_id'], $periodId);
        if ($metric === 'blood_glucose') {
            if ($data['blood_pressure_days'] !== null) $this->invalid();
            $data['glucose_days'] = $this->mapList($data['glucose_days'], function ($item): array {
                $day = $this->object($item, ['date', 'reading_count', 'mean', 'coverage']);
                $this->date($day['date']); $this->integer($day['reading_count'], 0, 40_000);
                $this->nullableDecimal($day['mean'], false); $this->coverage($day['coverage']); return $day;
            });
        } else {
            if ($data['glucose_days'] !== null) $this->invalid();
            $data['blood_pressure_days'] = $this->mapList($data['blood_pressure_days'], function ($item): array {
                $day = $this->object($item, ['date', 'reading_count', 'systolic_mean', 'diastolic_mean', 'coverage']);
                $this->date($day['date']); $this->integer($day['reading_count'], 0, 40_000);
                $this->nullableDecimal($day['systolic_mean'], false); $this->nullableDecimal($day['diastolic_mean'], false);
                $this->coverage($day['coverage']); return $day;
            });
        }
        return $data;
    }

    private function missingDays(mixed $value, string $metric, string $periodId): array
    {
        $data = $this->object($value, ['kind', 'metric', 'period_id', 'fully_missing_days', 'partial_coverage_days']);
        $this->literal($data['kind'], 'missing_days'); $this->literal($data['metric'], $metric); $this->literal($data['period_id'], $periodId);
        foreach (['fully_missing_days', 'partial_coverage_days'] as $field) {
            $data[$field] = $this->mapList($data[$field], function ($day): string { return $this->date($day); });
        }
        if (array_intersect($data['fully_missing_days'], $data['partial_coverage_days']) !== []) $this->invalid();
        return $data;
    }

    private function comparison(mixed $value, string $metric, array $periodIds): array
    {
        $data = $this->object($value, [
            'kind', 'metric', 'baseline', 'comparison', 'blood_glucose_change', 'systolic_change', 'diastolic_change', 'pulse_change',
        ]);
        $this->literal($data['kind'], 'comparison'); $this->literal($data['metric'], $metric);
        $data['baseline'] = $this->periodAggregate($data['baseline'], $metric, $periodIds[0]);
        $data['comparison'] = $this->periodAggregate($data['comparison'], $metric, $periodIds[1]);
        $changeFields = $metric === 'blood_glucose'
            ? ['blood_glucose_change'] : ['systolic_change', 'diastolic_change', 'pulse_change'];
        foreach (array_diff(['blood_glucose_change', 'systolic_change', 'diastolic_change', 'pulse_change'], $changeFields) as $field) {
            if ($data[$field] !== null) $this->invalid();
        }
        foreach ($changeFields as $field) if ($data[$field] !== null) $data[$field] = $this->change($data[$field]);
        return $data;
    }

    private function periodAggregate(mixed $value, string $metric, string $periodId): array
    {
        $data = $this->object($value, ['period_id', 'metric', 'reading_count', 'unit', 'glucose', 'blood_pressure']);
        $this->literal($data['period_id'], $periodId); $this->literal($data['metric'], $metric);
        $count = $this->integer($data['reading_count'], 0, 40_000);
        if ($metric === 'blood_glucose') {
            $this->literal($data['unit'], 'mmol/L');
            if ($data['blood_pressure'] !== null) $this->invalid();
            $data['glucose'] = $this->glucoseStats($data['glucose']);
            if ($data['glucose']['reading_count'] !== $count) $this->invalid();
        } else {
            $this->literal($data['unit'], 'mmHg');
            if ($data['glucose'] !== null) $this->invalid();
            $data['blood_pressure'] = $this->pressureStats($data['blood_pressure']);
            if ($data['blood_pressure']['reading_count'] !== $count) $this->invalid();
        }
        return $data;
    }

    private function change(mixed $value): array
    {
        $data = $this->object($value, ['status', 'difference', 'absolute_difference', 'percentage_difference', 'direction']);
        $this->oneOf($data['status'], ['completed', 'insufficient_data']);
        $this->nullableDecimal($data['difference'], true);
        $this->nullableDecimal($data['absolute_difference'], false);
        $this->nullableDecimal($data['percentage_difference'], true);
        if ($data['direction'] !== null) $this->oneOf($data['direction'], ['higher', 'lower', 'unchanged']);
        if ($data['status'] === 'completed') {
            if ($data['difference'] === null || $data['absolute_difference'] === null || $data['direction'] === null) $this->invalid();
        } elseif ($data['difference'] !== null || $data['absolute_difference'] !== null || $data['percentage_difference'] !== null || $data['direction'] !== null) {
            $this->invalid();
        }
        return $data;
    }

    private function validatePeriodIdentities(mixed $value, array $ids, array $periods, mixed $asOf): void
    {
        $items = $this->list($value);
        if (count($items) !== count($ids)) $this->invalid();
        $asOfTime = $this->instant($asOf);
        foreach ($items as $index => $item) {
            $periodId = $ids[$index];
            if (! is_string($periodId) || ! isset($periods[$periodId])) $this->invalid();
            $identity = $this->object($item, ['period_id', 'start_utc', 'end_utc', 'effective_end_utc']);
            $window = $periods[$periodId]['window'] ?? null;
            if (! is_array($window)) $this->invalid();
            $this->literal($identity['period_id'], $periodId);
            $start = $this->utcTimestamp($identity['start_utc']);
            $end = $this->utcTimestamp($identity['end_utc']);
            $effectiveEnd = $this->utcTimestamp($identity['effective_end_utc']);
            if ($start != $this->instant($window['start_utc'] ?? null)
                || $end != $this->instant($window['end_utc'] ?? null)
                || $effectiveEnd != min($end, $asOfTime)
                || $effectiveEnd <= $start) $this->invalid();
        }
    }

    private function periodMap(mixed $value): array
    {
        $map = [];
        foreach ($this->list($value) as $period) {
            if (! is_array($period) || ! is_string($period['period_id'] ?? null) || isset($map[$period['period_id']])) $this->invalid();
            $map[$period['period_id']] = $period;
        }
        return $map;
    }

    private function object(mixed $value, array $keys): array
    {
        if (! is_object($value)) $this->invalid();
        $fields = get_object_vars($value);
        $actual = array_keys($fields); sort($actual); sort($keys);
        if ($actual !== $keys) $this->invalid();
        return $fields;
    }

    private function list(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) $this->invalid();
        return $value;
    }

    private function toArrayList(mixed $value): array
    {
        return array_map(static fn ($item) => get_object_vars($item), $this->list($value));
    }

    private function mapList(mixed $value, callable $callback): array
    {
        return array_map($callback, $this->list($value));
    }

    private function string(mixed $value, int $min, int $max): string
    {
        if (! is_string($value) || strlen($value) < $min || strlen($value) > $max) $this->invalid();
        return $value;
    }

    private function integer(mixed $value, int $min, int $max): int
    {
        if (! is_int($value) || $value < $min || $value > $max) $this->invalid();
        return $value;
    }

    private function nullableDecimal(mixed $value, bool $signed): void
    {
        if ($value === null) return;
        $pattern = $signed ? '/^-?[0-9]+\.[0-9]{2}$/D' : '/^[0-9]+\.[0-9]{2}$/D';
        if (! is_string($value) || preg_match($pattern, $value) !== 1) $this->invalid();
    }

    private function utcTimestamp(mixed $value): DateTimeImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/D', $value) !== 1) $this->invalid();
        $instant = $this->instant($value);
        if ($instant->getOffset() !== 0) $this->invalid();
        return $instant;
    }

    private function instant(mixed $value): DateTimeImmutable
    {
        if (! is_string($value)) $this->invalid();
        try {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (\Throwable) {
            $this->invalid();
        }
    }

    private function date(mixed $value): string
    {
        $date = $this->string($value, 10, 10);
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($parsed === false || $parsed->format('Y-m-d') !== $date
            || ($errors !== false && ($errors['warning_count'] !== 0 || $errors['error_count'] !== 0))) $this->invalid();
        return $date;
    }

    private function coverage(mixed $value): void
    {
        $this->oneOf($value, ['complete_day', 'partial_current_day', 'partial_coverage_day']);
    }

    private function literal(mixed $value, mixed $expected): void
    {
        if ($value !== $expected) $this->invalid();
    }

    private function oneOf(mixed $value, array $choices): string
    {
        if (! is_string($value) || ! in_array($value, $choices, true)) $this->invalid();
        return $value;
    }

    private function uuid(string $value): bool
    {
        return preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/D', $value) === 1;
    }

    private function invalid(): never
    {
        throw new RuntimeException('Analytics service returned an invalid response.');
    }
}
