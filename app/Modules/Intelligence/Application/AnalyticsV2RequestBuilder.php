<?php

namespace App\Modules\Intelligence\Application;

use App\Modules\Intelligence\Exceptions\AnalyticsResourceLimitException;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

/** Builds one strict AI-03 V2 request and its request-local opaque-ref map. */
final class AnalyticsV2RequestBuilder
{
    public const MAX_REQUEST_BODY_BYTES = 8 * 1024 * 1024;
    public const MAX_TOTAL_READINGS = 40_000;
    public const MAX_READINGS_PER_ARRAY = 10_000;

    /**
     * @param array<string, array{start_utc: DateTimeImmutable, end_utc: DateTimeImmutable}> $windows
     * @param array<string, array{blood_pressure: list<Model>, blood_glucose: list<Model>}> $readings
     * @return array{payload: array<string,mixed>, source_reference_map: array<string,array<string,mixed>>}
     */
    public function build(
        string $requestId,
        DateTimeImmutable $asOf,
        string $timezone,
        array $plan,
        array $windows,
        array $readings,
    ): array {
        $refs = [];
        $periods = [];
        $readingSets = [];
        $readingSetByPeriod = [];
        $total = 0;

        foreach ($plan['periods'] as $index => $period) {
            $periodId = $period['period_id'];
            $window = $windows[$periodId] ?? null;
            if (! is_array($window) || ! isset($readings[$periodId])) {
                throw new RuntimeException('Analytics request preparation failed.');
            }
            $periods[] = [
                'period_id' => $periodId,
                'window' => [
                    'start_utc' => $this->utc($window['start_utc']),
                    'end_utc' => $this->utc($window['end_utc']),
                ],
            ];
            $setId = 'set'.($index + 1);
            $readingSetByPeriod[$periodId] = $setId;
            [$pressure, $pressureRefs] = $this->mapPressure(
                $readings[$periodId]['blood_pressure'], $window['start_utc'], $window['end_utc'], $asOf, array_keys($refs),
            );
            [$glucose, $glucoseRefs] = $this->mapGlucose(
                $readings[$periodId]['blood_glucose'], $window['start_utc'], $window['end_utc'], $asOf,
                array_keys($refs + $pressureRefs),
            );
            if (count($pressure) > self::MAX_READINGS_PER_ARRAY || count($glucose) > self::MAX_READINGS_PER_ARRAY) {
                throw new AnalyticsResourceLimitException('Selected readings exceed analytics service limits.');
            }
            $total += count($pressure) + count($glucose);
            if ($total > self::MAX_TOTAL_READINGS) {
                throw new AnalyticsResourceLimitException('Selected readings exceed analytics service limits.');
            }
            $refs += $pressureRefs + $glucoseRefs;
            $readingSets[] = [
                'reading_set_id' => $setId,
                'period_id' => $periodId,
                'blood_pressure_readings' => $pressure,
                'blood_glucose_readings' => $glucose,
            ];
        }

        $operations = [];
        foreach ($plan['operations'] as $operation) {
            if ($operation['operation'] === 'comparison') {
                $operations[] = [
                    'operation_id' => $operation['operation_id'],
                    'operation' => 'comparison',
                    'metric' => $operation['metric'],
                    'baseline_period_id' => $operation['baseline_period_id'],
                    'comparison_period_id' => $operation['comparison_period_id'],
                    'baseline_reading_set_id' => $readingSetByPeriod[$operation['baseline_period_id']],
                    'comparison_reading_set_id' => $readingSetByPeriod[$operation['comparison_period_id']],
                ];
                continue;
            }
            $operations[] = [
                'operation_id' => $operation['operation_id'],
                'operation' => $operation['operation'],
                'metric' => $operation['metric'],
                'period_id' => $operation['period_id'],
                'reading_set_id' => $readingSetByPeriod[$operation['period_id']],
            ];
        }

        $payload = [
            'contract_version' => '2',
            'request_id' => $requestId,
            'as_of' => $this->utc($asOf),
            'timezone' => $timezone,
            'periods' => $periods,
            'reading_sets' => $readingSets,
            'operations' => $operations,
        ];
        try {
            $body = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Analytics request preparation failed.');
        }
        if (strlen($body) > self::MAX_REQUEST_BODY_BYTES) {
            throw new AnalyticsResourceLimitException('Analytics request exceeds the supported body size.');
        }

        return ['payload' => $payload, 'source_reference_map' => $refs];
    }

    /** @param list<Model> $rows @return array{0:list<array<string,mixed>>,1:array<string,array<string,mixed>>} */
    private function mapPressure(array $rows, DateTimeImmutable $start, DateTimeImmutable $end, DateTimeImmutable $asOf, array $reservedRefs): array
    {
        $mapped = $refs = [];
        foreach ($rows as $row) {
            $time = $this->timestamp($row);
            if ($time < $start || $time >= $end || $time > $asOf) continue;
            if ($row->getAttribute('unit') !== 'mmHg') throw new RuntimeException('Analytics reading preparation failed.');
            $systolic = $this->integer($row->getAttribute('systolic'), 1, 65_535);
            $diastolic = $this->integer($row->getAttribute('diastolic'), 1, 65_535);
            $pulseRaw = $row->getAttribute('pulse');
            $pulse = $pulseRaw === null ? null : $this->integer($pulseRaw, 1, 65_535);
            if ($systolic === null || $diastolic === null || ($pulseRaw !== null && $pulse === null)) {
                throw new RuntimeException('Analytics reading preparation failed.');
            }
            $ref = $this->sourceRef($refs + array_fill_keys($reservedRefs, true));
            $mapped[] = ['source_ref' => $ref, 'measured_at' => $this->utc($time), 'systolic' => $systolic,
                'diastolic' => $diastolic, 'pulse' => $pulse, 'unit' => 'mmHg'];
            $refs[$ref] = [
                'metric' => 'blood_pressure', 'measured_at' => $this->utc($time),
                'systolic' => $systolic, 'diastolic' => $diastolic, 'pulse' => $pulse, 'unit' => 'mmHg',
            ];
        }
        return [$mapped, $refs];
    }

    /** @param list<Model> $rows @return array{0:list<array<string,mixed>>,1:array<string,array<string,mixed>>} */
    private function mapGlucose(array $rows, DateTimeImmutable $start, DateTimeImmutable $end, DateTimeImmutable $asOf, array $reservedRefs): array
    {
        $mapped = $refs = [];
        foreach ($rows as $row) {
            $time = $this->timestamp($row);
            if ($time < $start || $time >= $end || $time > $asOf) continue;
            $value = $row->getAttribute('value');
            $unit = $row->getAttribute('unit');
            $context = $row->getAttribute('context');
            if (! $this->positiveDecimal($value) || ! in_array($unit, ['mg/dL', 'mmol/L'], true)
                || ! in_array($context, ['fasting', 'after_meal', 'random', 'unspecified'], true)) {
                throw new RuntimeException('Analytics reading preparation failed.');
            }
            $ref = $this->sourceRef($refs + array_fill_keys($reservedRefs, true));
            $mapped[] = ['source_ref' => $ref, 'measured_at' => $this->utc($time), 'value' => $value,
                'unit' => $unit, 'context' => $context];
            $refs[$ref] = ['metric' => 'blood_glucose', 'measured_at' => $this->utc($time),
                'value' => (string) $value, 'unit' => $unit, 'context' => $context];
        }
        return [$mapped, $refs];
    }

    private function sourceRef(array $current): string
    {
        do {
            $ref = Str::random(32);
        } while (isset($current[$ref]));
        return $ref;
    }

    private function timestamp(Model $row): DateTimeImmutable
    {
        if ($row->getAttribute('timestamp_status') !== 'resolved') {
            throw new RuntimeException('Analytics reading preparation failed.');
        }
        $raw = $row->getRawOriginal('measured_at');
        if ($raw instanceof DateTimeInterface) $raw = $raw->format('Y-m-d H:i:s.u');
        if (! is_string($raw) || preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?(Z|[+-]\d{2}:\d{2})?$/D', $raw, $m) !== 1) {
            throw new RuntimeException('Analytics reading preparation failed.');
        }
        $fraction = str_pad($m[3] ?? '', 6, '0');
        $format = isset($m[4]) && $m[4] !== ''
            ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.uP', $m[1].' '.$m[2].'.'.$fraction.($m[4] === 'Z' ? '+00:00' : $m[4]))
            : DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $m[1].' '.$m[2].'.'.$fraction, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($format === false || ($errors !== false && ($errors['warning_count'] !== 0 || $errors['error_count'] !== 0))) {
            throw new RuntimeException('Analytics reading preparation failed.');
        }
        return $format->setTimezone(new DateTimeZone('UTC'));
    }

    private function integer(mixed $value, int $min, int $max): ?int
    {
        if (is_int($value)) return $value >= $min && $value <= $max ? $value : null;
        if (! is_string($value) || preg_match('/^[0-9]+$/D', $value) !== 1) return null;
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        return $parsed !== false && $parsed >= $min && $parsed <= $max ? $parsed : null;
    }

    private function positiveDecimal(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^[0-9]+(?:\.[0-9]{1,3})?$/D', $value) === 1
            && strlen(str_replace('.', '', $value)) <= 8
            && preg_match('/[1-9]/', $value) === 1;
    }

    private function utc(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
