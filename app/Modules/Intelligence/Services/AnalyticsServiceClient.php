<?php

namespace App\Modules\Intelligence\Services;

use App\Modules\Intelligence\Application\AssistantTurnDeadline;
use App\Modules\Intelligence\Exceptions\AnalyticsProcessingTimeoutException;
use App\Modules\Intelligence\Exceptions\AnalyticsConfigurationException;
use App\Modules\Intelligence\Exceptions\AssistantTurnDeadlineExceededException;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use JsonException;
use RuntimeException;
use stdClass;
use Throwable;

final class AnalyticsServiceClient
{
    private const ENDPOINT = '/api/v1/analytics';

    private const TOP_LEVEL_FIELDS = [
        'contract_version', 'algorithm_version', 'request_id', 'status', 'analysis',
        'summary', 'metrics', 'time_series', 'trends', 'data_quality', 'limitations',
    ];

    private const FAILURE_EVENT = 'intelligence.analytics.upstream_failure';

    private const FAILURE_CATEGORIES = [
        'configuration_preflight', 'connection', 'http_status', 'invalid_json', 'invalid_contract', 'unknown',
    ];

    /**
     * Send an already-prepared request payload matching the Python contract.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function analyze(array $payload, ?AssistantTurnDeadline $deadline = null): array
    {
        try {
            $apiKey = config('services.intelligence.api_key');
            if (! ServiceApiKey::isValid($apiKey)) {
                throw new AnalyticsConfigurationException('Analytics service request failed.');
            }

            $baseUrl = (string) config('services.intelligence.base_url');
            if (app()->environment('production')) {
                $parsedUrl = parse_url($baseUrl);
                if (! is_array($parsedUrl)
                    || filter_var($baseUrl, FILTER_VALIDATE_URL) === false
                    || strtolower((string) ($parsedUrl['scheme'] ?? '')) !== 'https'
                    || ! is_string($parsedUrl['host'] ?? null)
                    || $parsedUrl['host'] === '') {
                    throw new AnalyticsConfigurationException('Analytics service request failed.');
                }
            }
        } catch (Throwable $exception) {
            $this->logFailure('configuration_preflight', false, null, $payload);
            throw $exception;
        }

        try {
            $response = Http::baseUrl($baseUrl)
                ->connectTimeout($deadline?->boundedTimeout((float) config('services.intelligence.connect_timeout', 2))
                    ?? (float) config('services.intelligence.connect_timeout', 2))
                ->timeout($deadline?->boundedTimeout((float) config('services.intelligence.request_timeout', 12))
                    ?? (float) config('services.intelligence.request_timeout', 12))
                ->acceptJson()
                ->asJson()
                ->withHeaders(['X-Service-API-Key' => $apiKey])
                ->post(self::ENDPOINT, $payload);
        } catch (ConnectionException) {
            $this->logFailure('connection', true, null, $payload);
            throw new RuntimeException('Analytics service request failed.');
        } catch (AssistantTurnDeadlineExceededException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->logFailure('unknown', true, null, $payload);
            throw $exception;
        }

        if (! $response->successful()) {
            $this->logFailure('http_status', true, $response->status(), $payload);
            if ($response->status() === 504 && $this->isProcessingTimeout($response->body())) {
                throw new AnalyticsProcessingTimeoutException;
            }

            throw new RuntimeException('Analytics service request failed.');
        }

        try {
            $decoded = json_decode($response->body(), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->logFailure('invalid_json', true, $response->status(), $payload);
            throw $this->invalidResponse();
        } catch (Throwable $exception) {
            $this->logFailure('unknown', true, $response->status(), $payload);
            throw $exception;
        }

        try {
            return $this->validateResponse($decoded, $payload);
        } catch (Throwable $exception) {
            $category = $exception instanceof RuntimeException
                && $exception->getMessage() === 'Analytics service returned an invalid response.'
                    ? 'invalid_contract'
                    : 'unknown';
            $this->logFailure($category, true, $response->status(), $payload);
            throw $exception;
        }
    }

    /** Log only fixed diagnostic metadata; never include request or upstream contents. */
    private function logFailure(string $category, bool $configurationPreflightSucceeded, ?int $status, array $payload): void
    {
        $context = [
            'category' => in_array($category, self::FAILURE_CATEGORIES, true) ? $category : 'unknown',
            'configuration_preflight_succeeded' => $configurationPreflightSucceeded,
        ];
        if ($status !== null) {
            $context['http_status'] = $status;
        }

        $requestId = $payload['request_id'] ?? null;
        if (is_string($requestId)
            && preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/D', $requestId) === 1) {
            $context['correlation_id'] = $requestId;
        }

        try {
            Log::warning(self::FAILURE_EVENT, $context);
        } catch (Throwable) {
            // Diagnostics must never alter existing request failure behavior.
        }
    }

    private function isProcessingTimeout(string $body): bool
    {
        try {
            $decoded = json_decode($body, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        return $decoded instanceof stdClass
            && isset($decoded->error)
            && $decoded->error instanceof stdClass
            && ($decoded->error->code ?? null) === 'processing_timeout';
    }

    /** Validate known fields and project away approved additive top-level fields. */
    private function validateResponse(mixed $response, array $request): array
    {
        $data = $this->objectFields($response, self::TOP_LEVEL_FIELDS, allowUnknown: true);

        if ($data['contract_version'] !== '1'
            || ! is_string($data['algorithm_version'])
            || $data['algorithm_version'] === ''
            || ! is_string($data['request_id'])
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $data['request_id']) !== 1
            || ! in_array($data['status'], ['complete', 'partial', 'insufficient_data'], true)) {
            throw $this->invalidResponse();
        }

        $data['analysis'] = $this->analysis($data['analysis']);
        $data['summary'] = $this->summary($data['summary']);
        $data['metrics'] = $this->metrics($data['metrics']);
        $data['time_series'] = $this->timeSeries($data['time_series']);
        $data['trends'] = $this->trends($data['trends']);
        $data['data_quality'] = $this->dataQuality($data['data_quality']);
        $data['limitations'] = $this->stringList($data['limitations']);

        $this->assertResponseCorrelation($data, $request);

        return $data;
    }

    /** Reject a valid-looking response that belongs to a different request or analysis window. */
    private function assertResponseCorrelation(array $response, array $request): void
    {
        $requestAnalysis = $request['analysis_period'] ?? null;
        $responseAnalysis = $response['analysis'];

        if (! is_string($request['request_id'] ?? null)
            || $response['request_id'] !== $request['request_id']
            || ! is_array($requestAnalysis)
            || ! array_key_exists('period', $requestAnalysis)
            || ! array_key_exists('timezone', $requestAnalysis)
            || ! array_key_exists('current_window', $requestAnalysis)
            || ! array_key_exists('comparison_window', $requestAnalysis)
            || $responseAnalysis['period'] !== $requestAnalysis['period']
            || $responseAnalysis['timezone'] !== $requestAnalysis['timezone']
            || ! $this->sameUtcInstant($responseAnalysis['as_of'], $request['as_of'] ?? null)
            || ! $this->sameWindow($responseAnalysis['current_window'], $requestAnalysis['current_window'])) {
            throw $this->invalidResponse();
        }

        $expectedComparison = $requestAnalysis['comparison_window'];
        $actualComparison = $responseAnalysis['comparison_window'];
        if ($expectedComparison === null) {
            if ($actualComparison !== null) {
                throw $this->invalidResponse();
            }

            return;
        }

        if ($actualComparison === null || ! $this->sameWindow($actualComparison, $expectedComparison)) {
            throw $this->invalidResponse();
        }
    }

    private function sameWindow(mixed $actual, mixed $expected): bool
    {
        return is_array($actual)
            && is_array($expected)
            && array_key_exists('start_utc', $actual)
            && array_key_exists('end_utc', $actual)
            && array_key_exists('start_utc', $expected)
            && array_key_exists('end_utc', $expected)
            && $this->sameUtcInstant($actual['start_utc'], $expected['start_utc'])
            && $this->sameUtcInstant($actual['end_utc'], $expected['end_utc']);
    }

    private function sameUtcInstant(mixed $actual, mixed $expected): bool
    {
        if (! is_string($actual) || ! is_string($expected)) {
            return false;
        }

        $actualInstant = $this->utcDateTime($actual);
        $expectedInstant = $this->utcDateTime($expected);

        return $actualInstant->format('U.u') === $expectedInstant->format('U.u');
    }

    private function analysis(mixed $value): array
    {
        $data = $this->objectFields($value, [
            'period', 'timezone', 'as_of', 'current_window', 'comparison_window',
        ]);
        $this->oneOf($data['period'], ['7d', '30d', '90d', 'custom']);
        $this->string($data['timezone']);
        $this->utcDateTime($data['as_of']);
        $data['current_window'] = $this->window($data['current_window']);
        $data['comparison_window'] = $data['comparison_window'] === null
            ? null
            : $this->window($data['comparison_window']);

        return $data;
    }

    private function window(mixed $value): array
    {
        $data = $this->objectFields($value, ['start_utc', 'end_utc']);
        $start = $this->utcDateTime($data['start_utc']);
        $end = $this->utcDateTime($data['end_utc']);
        if ($end <= $start) {
            throw $this->invalidResponse();
        }

        return $data;
    }

    private function summary(mixed $value): array
    {
        $data = $this->objectFields($value, ['blood_pressure', 'blood_glucose']);
        $this->status($data['blood_pressure']);
        $this->status($data['blood_glucose']);

        return $data;
    }

    private function metrics(mixed $value): array
    {
        $data = $this->objectFields($value, ['blood_pressure', 'blood_glucose']);
        $data['blood_pressure'] = $this->bloodPressureMetrics($data['blood_pressure']);
        $data['blood_glucose'] = $this->bloodGlucoseMetrics($data['blood_glucose']);

        return $data;
    }

    private function bloodPressureMetrics(mixed $value): array
    {
        $data = $this->objectFields($value, ['reading_count', 'unit', 'systolic', 'diastolic', 'pulse']);
        $this->nonNegativeInteger($data['reading_count']);
        $this->literal($data['unit'], 'mmHg');
        foreach (['systolic', 'diastolic', 'pulse'] as $field) {
            $data[$field] = $this->integerStatistic($data[$field]);
        }

        return $data;
    }

    private function integerStatistic(mixed $value): array
    {
        $data = $this->objectFields($value, ['reading_count', 'mean', 'minimum', 'maximum']);
        $this->nonNegativeInteger($data['reading_count']);
        $this->nullable($data['mean'], fn ($v) => $this->statisticDecimal($v));
        foreach (['minimum', 'maximum'] as $field) {
            $this->nullable($data[$field], fn ($v) => $this->boundedInteger($v, 1, 65_535));
        }

        return $data;
    }

    private function bloodGlucoseMetrics(mixed $value): array
    {
        $data = $this->objectFields($value, [
            'reading_count', 'unit', 'mean', 'minimum', 'maximum', 'by_context',
        ]);
        $this->nonNegativeInteger($data['reading_count']);
        $this->literal($data['unit'], 'mmol/L');
        foreach (['mean', 'minimum', 'maximum'] as $field) {
            $this->nullable($data[$field], fn ($v) => $this->statisticDecimal($v));
        }
        $contexts = $this->objectFields($data['by_context'], [
            'fasting', 'after_meal', 'random', 'unspecified',
        ]);
        foreach (array_keys($contexts) as $context) {
            $contexts[$context] = $this->glucoseStatistic($contexts[$context]);
        }
        $data['by_context'] = $contexts;

        return $data;
    }

    private function glucoseStatistic(mixed $value): array
    {
        $data = $this->objectFields($value, ['reading_count', 'mean', 'minimum', 'maximum']);
        $this->nonNegativeInteger($data['reading_count']);
        foreach (['mean', 'minimum', 'maximum'] as $field) {
            $this->nullable($data[$field], fn ($v) => $this->statisticDecimal($v));
        }

        return $data;
    }

    private function timeSeries(mixed $value): array
    {
        $data = $this->objectFields($value, ['blood_pressure', 'blood_glucose']);
        $data['blood_pressure'] = $this->arrayOf($data['blood_pressure'], fn ($v) => $this->bloodPressureDay($v));
        $data['blood_glucose'] = $this->arrayOf($data['blood_glucose'], fn ($v) => $this->bloodGlucoseDay($v));

        return $data;
    }

    private function bloodPressureDay(mixed $value): array
    {
        $data = $this->objectFields($value, [
            'date', 'reading_count', 'systolic_mean', 'diastolic_mean', 'coverage',
        ]);
        $this->date($data['date']);
        $this->nonNegativeInteger($data['reading_count']);
        $this->nullable($data['systolic_mean'], fn ($v) => $this->statisticDecimal($v));
        $this->nullable($data['diastolic_mean'], fn ($v) => $this->statisticDecimal($v));
        $this->coverage($data['coverage']);

        return $data;
    }

    private function bloodGlucoseDay(mixed $value): array
    {
        $data = $this->objectFields($value, ['date', 'reading_count', 'mean', 'coverage']);
        $this->date($data['date']);
        $this->nonNegativeInteger($data['reading_count']);
        $this->nullable($data['mean'], fn ($v) => $this->statisticDecimal($v));
        $this->coverage($data['coverage']);

        return $data;
    }

    private function trends(mixed $value): array
    {
        $data = $this->objectFields($value, ['systolic', 'diastolic', 'pulse', 'blood_glucose']);
        foreach (array_keys($data) as $metric) {
            $data[$metric] = $this->trend($data[$metric]);
        }

        return $data;
    }

    private function trend(mixed $value): array
    {
        $data = $this->objectFields($value, ['status', 'delta', 'percent_delta', 'direction']);
        $this->oneOf($data['status'], ['not_requested', 'complete', 'insufficient_data']);
        $this->nullable($data['delta'], fn ($v) => $this->decimal($v));
        $this->nullable($data['percent_delta'], fn ($v) => $this->decimal($v));
        $this->nullable($data['direction'], fn ($v) => $this->oneOf($v, ['higher', 'lower', 'unchanged']));

        if ($data['status'] === 'complete') {
            if ($data['delta'] === null || $data['direction'] === null) {
                throw $this->invalidResponse();
            }
        } elseif ($data['delta'] !== null || $data['percent_delta'] !== null || $data['direction'] !== null) {
            throw $this->invalidResponse();
        }

        return $data;
    }

    private function dataQuality(mixed $value): array
    {
        $data = $this->objectFields($value, [
            'received', 'included', 'excluded', 'duplicate_timestamp_groups',
            'duplicate_excess_readings', 'null_pulse_count', 'incomplete_current_day',
            'day_coverage', 'warnings',
        ]);
        $data['received'] = $this->windowCounts($data['received']);
        $data['included'] = $this->windowCounts($data['included']);
        $data['excluded'] = $this->windowExcluded($data['excluded']);
        $data['duplicate_timestamp_groups'] = $this->windowDuplicates($data['duplicate_timestamp_groups']);
        $data['duplicate_excess_readings'] = $this->windowDuplicates($data['duplicate_excess_readings']);
        $data['null_pulse_count'] = $this->nullPulseCount($data['null_pulse_count']);
        $data['incomplete_current_day'] = $data['incomplete_current_day'] === null
            ? null
            : $this->incompleteCurrentDay($data['incomplete_current_day']);
        $data['day_coverage'] = $this->dayCoverage($data['day_coverage']);
        $data['warnings'] = $this->stringList($data['warnings']);

        return $data;
    }

    private function windowCounts(mixed $value): array
    {
        $data = $this->objectFields($value, ['current', 'comparison']);
        foreach (['current', 'comparison'] as $window) {
            $counts = $this->objectFields($data[$window], ['blood_pressure', 'blood_glucose']);
            $this->nonNegativeInteger($counts['blood_pressure']);
            $this->nonNegativeInteger($counts['blood_glucose']);
            $data[$window] = $counts;
        }

        return $data;
    }

    private function windowExcluded(mixed $value): array
    {
        $data = $this->objectFields($value, ['current', 'comparison']);
        foreach (['current', 'comparison'] as $window) {
            $measurements = $this->objectFields($data[$window], ['blood_pressure', 'blood_glucose']);
            foreach (['blood_pressure', 'blood_glucose'] as $type) {
                $excluded = $this->objectFields($measurements[$type], ['after_as_of', 'outside_window']);
                $this->nonNegativeInteger($excluded['after_as_of']);
                $this->nonNegativeInteger($excluded['outside_window']);
                $measurements[$type] = $excluded;
            }
            $data[$window] = $measurements;
        }

        return $data;
    }

    private function windowDuplicates(mixed $value): array
    {
        $data = $this->objectFields($value, ['current', 'comparison']);
        foreach (['current', 'comparison'] as $window) {
            $counts = $this->objectFields($data[$window], ['blood_pressure', 'blood_glucose']);
            $this->nonNegativeInteger($counts['blood_pressure']);
            $this->nonNegativeInteger($counts['blood_glucose']);
            $data[$window] = $counts;
        }

        return $data;
    }

    private function nullPulseCount(mixed $value): array
    {
        $data = $this->objectFields($value, ['current', 'comparison']);
        $this->nonNegativeInteger($data['current']);
        $this->nonNegativeInteger($data['comparison']);

        return $data;
    }

    private function incompleteCurrentDay(mixed $value): array
    {
        $data = $this->objectFields($value, [
            'date', 'cutoff_utc', 'blood_pressure_readings', 'blood_glucose_readings',
        ]);
        $this->date($data['date']);
        $this->utcDateTime($data['cutoff_utc']);
        $this->nonNegativeInteger($data['blood_pressure_readings']);
        $this->nonNegativeInteger($data['blood_glucose_readings']);

        return $data;
    }

    private function dayCoverage(mixed $value): array
    {
        $data = $this->objectFields($value, ['current', 'comparison']);
        foreach (['current', 'comparison'] as $window) {
            $measurements = $this->objectFields($data[$window], ['blood_pressure', 'blood_glucose']);
            foreach (['blood_pressure', 'blood_glucose'] as $type) {
                $coverage = $this->objectFields($measurements[$type], [
                    'fully_missing_days', 'partial_coverage_days',
                ]);
                $coverage['fully_missing_days'] = $this->arrayOf($coverage['fully_missing_days'], fn ($v) => $this->date($v));
                $coverage['partial_coverage_days'] = $this->arrayOf($coverage['partial_coverage_days'], fn ($v) => $this->date($v));
                $measurements[$type] = $coverage;
            }
            $data[$window] = $measurements;
        }

        return $data;
    }

    private function objectFields(mixed $value, array $required, bool $allowUnknown = false): array
    {
        if (! $value instanceof stdClass) {
            throw $this->invalidResponse();
        }

        $properties = get_object_vars($value);
        if (array_diff($required, array_keys($properties)) !== []) {
            throw $this->invalidResponse();
        }
        if (! $allowUnknown && array_diff(array_keys($properties), $required) !== []) {
            throw $this->invalidResponse();
        }

        return array_intersect_key($properties, array_fill_keys($required, true));
    }

    private function arrayOf(mixed $value, callable $validateItem): array
    {
        if (! is_array($value)) {
            throw $this->invalidResponse();
        }
        foreach ($value as $item) {
            $validateItem($item);
        }

        return $value;
    }

    private function stringList(mixed $value): array
    {
        return $this->arrayOf($value, fn ($item) => $this->string($item));
    }

    private function date(mixed $value): void
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1
            || substr($value, 0, 4) === '0000') {
            throw $this->invalidResponse();
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false
            || $date->format('Y-m-d') !== $value
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw $this->invalidResponse();
        }
    }

    private function utcDateTime(mixed $value): DateTimeImmutable
    {
        if (! is_string($value)
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/', $value) !== 1
            || substr($value, 0, 4) === '0000') {
            throw $this->invalidResponse();
        }

        try {
            $dateTime = new DateTimeImmutable($value);
        } catch (Throwable) {
            throw $this->invalidResponse();
        }

        $fraction = strpos($value, '.') !== false;
        $base = substr($value, 0, 19);
        $components = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s', $base);
        $errors = DateTimeImmutable::getLastErrors();
        if ($components === false
            || $components->format('Y-m-d\\TH:i:s') !== $base
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || ($fraction && preg_match('/\\.\\d{1,6}(?:Z|[+-]\\d{2}:\\d{2})$/', $value) !== 1)
            || $dateTime->getOffset() !== 0) {
            throw $this->invalidResponse();
        }

        return $dateTime;
    }

    private function nonNegativeInteger(mixed $value): void
    {
        $this->boundedInteger($value, 0, PHP_INT_MAX);
    }

    private function boundedInteger(mixed $value, int $minimum, int $maximum): void
    {
        if (! is_int($value) || $value < $minimum || $value > $maximum) {
            throw $this->invalidResponse();
        }
    }

    private function statisticDecimal(mixed $value): void
    {
        $this->pattern($value, '/^[0-9]+\.[0-9]{2}$/');
    }

    private function decimal(mixed $value): void
    {
        $this->pattern($value, '/^-?[0-9]+\.[0-9]{2}$/');
    }

    private function pattern(mixed $value, string $pattern): void
    {
        if (! is_string($value) || preg_match($pattern, $value) !== 1) {
            throw $this->invalidResponse();
        }
    }

    private function string(mixed $value): void
    {
        if (! is_string($value)) {
            throw $this->invalidResponse();
        }
    }

    private function literal(mixed $value, string $expected): void
    {
        if ($value !== $expected) {
            throw $this->invalidResponse();
        }
    }

    private function oneOf(mixed $value, array $allowed): void
    {
        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            throw $this->invalidResponse();
        }
    }

    private function status(mixed $value): void
    {
        $this->oneOf($value, ['complete', 'partial', 'insufficient_data']);
    }

    private function coverage(mixed $value): void
    {
        $this->oneOf($value, ['complete_day', 'partial_current_day', 'partial_coverage_day']);
    }

    private function nullable(mixed $value, callable $validate): void
    {
        if ($value !== null) {
            $validate($value);
        }
    }

    private function invalidResponse(): RuntimeException
    {
        return new RuntimeException('Analytics service returned an invalid response.');
    }
}
