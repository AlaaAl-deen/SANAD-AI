<?php

namespace App\Modules\Intelligence\Application;

use App\Modules\Intelligence\Exceptions\AnalyticsResourceLimitException;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Model;
use JsonException;

/** Maps only the approved analytics fields from effective HealthData rows. */
class AnalyticsRequestBuilder
{
    public const MAX_REQUEST_BODY_BYTES = 8 * 1024 * 1024;

    public const MAX_TOTAL_READINGS = 40_000;

    /**
     * @param  list<Model>  $currentPressure
     * @param  list<Model>  $currentGlucose
     * @param  list<Model>|null  $comparisonPressure
     * @param  list<Model>|null  $comparisonGlucose
     * @param  array{period: string, timezone: string, start_date: ?string, end_date: ?string}  $selection
     * @param  array{start_utc: DateTimeImmutable, end_utc: DateTimeImmutable}  $currentWindow
     * @param  array{start_utc: DateTimeImmutable, end_utc: DateTimeImmutable}|null  $comparisonWindow
     * @return array{payload: array<string, mixed>, omissions: array<string, mixed>}
     */
    public function build(
        string $requestId,
        DateTimeImmutable $asOf,
        array $selection,
        array $currentWindow,
        DateTimeImmutable $currentNominalEnd,
        ?array $comparisonWindow,
        array $currentPressure,
        array $currentGlucose,
        ?array $comparisonPressure,
        ?array $comparisonGlucose,
    ): array {
        $omissions = [
            'unresolvable_timestamps' => ['blood_pressure' => 0, 'blood_glucose' => 0],
            'invalid_reading_fields' => ['blood_pressure' => 0, 'blood_glucose' => 0],
        ];

        [$currentPressurePayload, $skipped] = $this->mapPressure($currentPressure, $currentWindow['start_utc'], $currentNominalEnd);
        $omissions['unresolvable_timestamps']['blood_pressure'] += $skipped['timestamp'];
        $omissions['invalid_reading_fields']['blood_pressure'] += $skipped['fields'];
        [$currentGlucosePayload, $skipped] = $this->mapGlucose($currentGlucose, $currentWindow['start_utc'], $currentNominalEnd);
        $omissions['unresolvable_timestamps']['blood_glucose'] += $skipped['timestamp'];
        $omissions['invalid_reading_fields']['blood_glucose'] += $skipped['fields'];

        $currentSet = [
            'blood_pressure_readings' => $currentPressurePayload,
            'blood_glucose_readings' => $currentGlucosePayload,
        ];
        $comparisonSet = null;
        if ($comparisonWindow !== null) {
            [$comparisonPressurePayload, $skipped] = $this->mapPressure(
                $comparisonPressure ?? [], $comparisonWindow['start_utc'], $comparisonWindow['end_utc'],
            );
            $omissions['unresolvable_timestamps']['blood_pressure'] += $skipped['timestamp'];
            $omissions['invalid_reading_fields']['blood_pressure'] += $skipped['fields'];
            [$comparisonGlucosePayload, $skipped] = $this->mapGlucose(
                $comparisonGlucose ?? [], $comparisonWindow['start_utc'], $comparisonWindow['end_utc'],
            );
            $omissions['unresolvable_timestamps']['blood_glucose'] += $skipped['timestamp'];
            $omissions['invalid_reading_fields']['blood_glucose'] += $skipped['fields'];
            $comparisonSet = [
                'blood_pressure_readings' => $comparisonPressurePayload,
                'blood_glucose_readings' => $comparisonGlucosePayload,
            ];
        }

        $payload = [
            'contract_version' => '1',
            'request_id' => $requestId,
            'as_of' => $this->utc($asOf),
            'analysis_period' => [
                'period' => $selection['period'],
                'timezone' => $selection['timezone'],
                'start_date' => $selection['start_date'],
                'end_date' => $selection['end_date'],
                'current_window' => $this->windowPayload($currentWindow),
                'comparison_window' => $comparisonWindow === null ? null : $this->windowPayload($comparisonWindow),
            ],
            'current_readings' => $currentSet,
        ];
        if ($comparisonSet !== null) {
            $payload['comparison_readings'] = $comparisonSet;
        }

        $readingCount = count($currentPressurePayload) + count($currentGlucosePayload)
            + count($comparisonSet['blood_pressure_readings'] ?? [])
            + count($comparisonSet['blood_glucose_readings'] ?? []);
        if (count($currentPressurePayload) > AnalyticsReadingRepository::MAX_READINGS_PER_SET
            || count($currentGlucosePayload) > AnalyticsReadingRepository::MAX_READINGS_PER_SET
            || count($comparisonSet['blood_pressure_readings'] ?? []) > AnalyticsReadingRepository::MAX_READINGS_PER_SET
            || count($comparisonSet['blood_glucose_readings'] ?? []) > AnalyticsReadingRepository::MAX_READINGS_PER_SET
            || $readingCount > self::MAX_TOTAL_READINGS) {
            throw new AnalyticsResourceLimitException('Selected readings exceed analytics service limits.');
        }
        try {
            $body = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new \LogicException('Analytics request could not be encoded.');
        }
        if (strlen($body) > self::MAX_REQUEST_BODY_BYTES) {
            throw new AnalyticsResourceLimitException('Analytics request exceeds the supported body size.');
        }

        return ['payload' => $payload, 'omissions' => $omissions];
    }

    /** @return array{0: list<array<string, mixed>>, 1: array{timestamp: int, fields: int}} */
    private function mapPressure(array $readings, DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $mapped = [];
        $skipped = ['timestamp' => 0, 'fields' => 0];
        foreach ($readings as $reading) {
            if ($reading->getAttribute('timestamp_status') !== 'resolved') {
                continue;
            }
            $timestamp = $this->timestamp($reading);
            if ($timestamp === null) {
                $skipped['timestamp']++;

                continue;
            }
            if ($timestamp < $start || $timestamp >= $end) {
                continue;
            }

            $systolic = $this->integer($reading->getAttribute('systolic'), 1, 65_535);
            $diastolic = $this->integer($reading->getAttribute('diastolic'), 1, 65_535);
            $pulseValue = $reading->getAttribute('pulse');
            $pulse = $pulseValue === null ? null : $this->integer($pulseValue, 1, 65_535);
            if ($systolic === null || $diastolic === null || ($pulseValue !== null && $pulse === null)
                || $reading->getAttribute('unit') !== 'mmHg') {
                $skipped['fields']++;

                continue;
            }

            $mapped[] = [
                'measured_at' => $this->utc($timestamp),
                'systolic' => $systolic,
                'diastolic' => $diastolic,
                'pulse' => $pulse,
                'unit' => 'mmHg',
            ];
        }

        return [$mapped, $skipped];
    }

    /** @return array{0: list<array<string, mixed>>, 1: array{timestamp: int, fields: int}} */
    private function mapGlucose(array $readings, DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $mapped = [];
        $skipped = ['timestamp' => 0, 'fields' => 0];
        foreach ($readings as $reading) {
            if ($reading->getAttribute('timestamp_status') !== 'resolved') {
                continue;
            }
            $timestamp = $this->timestamp($reading);
            if ($timestamp === null) {
                $skipped['timestamp']++;

                continue;
            }
            if ($timestamp < $start || $timestamp >= $end) {
                continue;
            }

            $value = $reading->getAttribute('value');
            $unit = $reading->getAttribute('unit');
            $context = $reading->getAttribute('context');
            if (! $this->positiveDecimalString($value)
                || ! in_array($unit, ['mg/dL', 'mmol/L'], true)
                || ! in_array($context, ['fasting', 'after_meal', 'random', 'unspecified'], true)) {
                $skipped['fields']++;

                continue;
            }

            $mapped[] = [
                'measured_at' => $this->utc($timestamp),
                'value' => $value,
                'unit' => $unit,
                'context' => $context,
            ];
        }

        return [$mapped, $skipped];
    }

    private function timestamp(Model $reading): ?DateTimeImmutable
    {
        $raw = $reading->getRawOriginal('measured_at');
        if ($raw instanceof DateTimeInterface) {
            // Resolved DATETIME values contain UTC clock fields without an offset.
            $raw = $raw->format('Y-m-d H:i:s.u');
        }
        if (! is_string($raw) || preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?(Z|[+-]\d{2}:\d{2})?$/', $raw, $parts) !== 1
            || $parts[1] < '0001-01-01') {
            return null;
        }

        $hasOffset = isset($parts[4]) && $parts[4] !== '';
        $fraction = $parts[3] ?? '';
        $fraction = str_pad($fraction, 6, '0');
        $wall = $parts[1].' '.$parts[2].'.'.$fraction;

        if ($hasOffset) {
            $offset = $parts[4] === 'Z' ? '+00:00' : $parts[4];
            $normalized = $parts[1].' '.$parts[2].'.'.$fraction.$offset;
            $result = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.uP', $normalized);
            $errors = DateTimeImmutable::getLastErrors();
            if ($result === false || $result->format('Y-m-d H:i:s.uP') !== $normalized
                || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                return null;
            }

            return $result->setTimezone(new DateTimeZone('UTC'));
        }

        $wallAsUtc = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $wall, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($wallAsUtc === false || $wallAsUtc->format('Y-m-d H:i:s.u') !== $wall
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return $wallAsUtc;
    }

    private function integer(mixed $value, int $minimum, int $maximum): ?int
    {
        if (is_int($value)) {
            return $value >= $minimum && $value <= $maximum ? $value : null;
        }
        if (! is_string($value) || preg_match('/^[0-9]+$/', $value) !== 1) {
            return null;
        }
        $integer = filter_var($value, FILTER_VALIDATE_INT);

        return $integer !== false && $integer >= $minimum && $integer <= $maximum ? $integer : null;
    }

    private function positiveDecimalString(mixed $value): bool
    {
        if (! is_string($value) || preg_match('/^[0-9]+(?:\.[0-9]{1,3})?$/', $value) !== 1
            || strlen(str_replace('.', '', $value)) > 8) {
            return false;
        }

        return preg_match('/[1-9]/', $value) === 1;
    }

    private function windowPayload(array $window): array
    {
        return ['start_utc' => $this->utc($window['start_utc']), 'end_utc' => $this->utc($window['end_utc'])];
    }

    private function utc(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
