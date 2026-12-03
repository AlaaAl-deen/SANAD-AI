<?php

namespace App\Modules\Intelligence\Services;

use App\Modules\Intelligence\Application\AssistantTurnDeadline;
use App\Modules\Intelligence\Exceptions\AssistantTurnDeadlineExceededException;
use App\Modules\Intelligence\Exceptions\AnalyticsConfigurationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;
use RuntimeException;
use stdClass;

/** Sends a strict, request-scoped assistant contract to the Python service. */
final class AssistantServiceClient
{
    private const ENDPOINT = '/api/v1/assistant';

    private const TRANSPORT_FAILURE_EVENT = 'intelligence.assistant.upstream_failure';

    private const UUID_PATTERN = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[1-8][0-9a-fA-F]{3}-[89aAbB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}$/D';

    private const FACT_ID_PATTERN = '/^f_[0-9a-f]{8}$/D';

    private const DECIMAL_PATTERN = '/^-?(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,6})?$/D';

    private const FACT_TYPES = [
        'reading_count', 'statistic', 'trend', 'comparison', 'quality', 'latest_reading', 'reading', 'reading_set', 'finding', 'medication_schedule', 'dose_occurrence', 'medication_reminder', 'analytics_operation',
    ];

    private const FACT_UNITS = ['mmHg', 'mg/dL', 'mmol/L', 'bpm', '%', 'days'];

    private const COUNT_METRICS = ['bp_reading_count', 'glucose_reading_count'];

    private const MEASUREMENT_METRICS = ['systolic', 'diastolic', 'pulse', 'blood_glucose'];

    private const ERROR_CATEGORIES = [
        'disabled', 'unavailable', 'timeout', 'invalid_output', 'insufficient_data', 'unsupported_input',
    ];

    private const VALIDATION_LOCATION_FIELDS = [
        'body', 'request_id', 'request_type', 'language', 'context', 'period', 'timezone', 'as_of',
        'facts', 'fact_id', 'fact_type', 'value', 'kind', 'metric', 'unit', 'status', 'reading_count',
        'mean', 'minimum', 'maximum', 'current_value', 'comparison_value', 'direction', 'delta', 'percent_delta', 'current_count',
        'comparison_count', 'fully_missing_days', 'partial_coverage_days', 'warnings', 'measurement',
        'recorded_date', 'code', 'scope', 'intent',
        'summary', 'detailed_explanation', 'conversation',
        'count', 'statistic', 'trend', 'comparison', 'quality', 'latest_reading', 'finding',
    ];

    private const VALIDATION_ERROR_TYPES = [
        'missing', 'extra_forbidden', 'literal_error', 'string_pattern_mismatch', 'string_too_short',
        'string_too_long', 'string_type', 'int_type', 'int_parsing', 'bool_type', 'float_type',
        'float_parsing', 'list_type', 'dict_type', 'model_type', 'model_attributes_type', 'union_tag_invalid',
        'union_tag_not_found', 'greater_than_equal', 'less_than_equal', 'too_long', 'too_short',
        'value_error', 'date_from_datetime_parsing', 'date_parsing', 'enum', 'json_invalid',
    ];

    /**
     * Send an already-prepared request matching the Python assistant contract.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function respond(array $payload, ?AssistantTurnDeadline $deadline = null): array
    {
        $apiKey = config('services.intelligence.api_key');
        if (! ServiceApiKey::isValid($apiKey)) {
            throw new AnalyticsConfigurationException('Assistant service request failed.');
        }

        $baseUrl = $this->baseUrl(config('services.intelligence.base_url'));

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
            $this->logTransportFailure('connection');
            throw new RuntimeException('Assistant service request failed.');
        } catch (AssistantTurnDeadlineExceededException $exception) {
            throw $exception;
        } catch (\Throwable) {
            $this->logTransportFailure('unknown');
            throw new RuntimeException('Assistant service request failed.');
        }

        if (! $response->successful()) {
            if ($response->status() === 422) {
                // A validation response is one upstream failure. Its bounded
                // diagnostic event includes the HTTP status, so avoid also
                // emitting a duplicate generic transport warning.
                $this->logValidationFailure($response);
            } else {
                $this->logTransportFailure('http_status', $response->status());
            }
            throw new RuntimeException('Assistant service request failed.');
        }

        try {
            $decoded = json_decode($response->body(), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $this->invalidResponse();
        }

        return $this->validateResponse($decoded, $payload);
    }

    /** Planner sees only the user question and bounded calendar context. */
    public function plan(array $payload, ?AssistantTurnDeadline $deadline = null): array
    {
        $apiKey = config('services.intelligence.api_key');
        if (! ServiceApiKey::isValid($apiKey)) {
            throw new AnalyticsConfigurationException('Assistant service request failed.');
        }
        try {
            $response = Http::baseUrl($this->baseUrl(config('services.intelligence.base_url')))
                ->connectTimeout($deadline?->boundedTimeout((float) config('services.intelligence.connect_timeout', 2))
                    ?? (float) config('services.intelligence.connect_timeout', 2))
                ->timeout($deadline?->boundedTimeout((float) config('services.intelligence.request_timeout', 12))
                    ?? (float) config('services.intelligence.request_timeout', 12))->acceptJson()->asJson()
                ->withHeaders(['X-Service-API-Key' => $apiKey])->post('/api/v1/assistant/plan', $payload);
        } catch (ConnectionException) {
            $this->logTransportFailure('connection');
            throw new RuntimeException('Assistant service request failed.');
        } catch (AssistantTurnDeadlineExceededException $exception) {
            throw $exception;
        } catch (\Throwable) {
            $this->logTransportFailure('unknown');
            throw new RuntimeException('Assistant service request failed.');
        }
        if (! $response->successful()) {
            $this->logTransportFailure('http_status', $response->status());
            throw new RuntimeException('Assistant service request failed.');
        }
        $data = json_decode($response->body(), true);
        if (! is_array($data) || array_diff(array_keys($data), ['status','query_type','metric','start_date','end_date']) !== []
            || ! in_array($data['status'] ?? null, ['planned','ambiguous','unsupported'], true)) throw $this->invalidResponse();
        if ($data['status'] !== 'planned') {
            foreach (['query_type','metric','start_date','end_date'] as $field) {
                if (($data[$field] ?? null) !== null) throw $this->invalidResponse();
            }
            return ['status'=>$data['status']];
        }
        foreach (['query_type','metric','start_date','end_date'] as $field) if (! array_key_exists($field, $data)) throw $this->invalidResponse();
        $healthTypes = ['latest_reading','period_readings','statistics'];
        $medicationTypes = ['medication_list','medication_schedule','dose_occurrence_history','upcoming_occurrences','medication_reminder_status'];
        if (! in_array($data['query_type'], [...$healthTypes, ...$medicationTypes], true)
            || (in_array($data['query_type'], $healthTypes, true)
                ? ! in_array($data['metric'], ['blood_pressure','blood_glucose'], true)
                : $data['metric'] !== null)) throw $this->invalidResponse();
        if (($data['start_date'] === null) !== ($data['end_date'] === null)) throw $this->invalidResponse();
        foreach (['start_date','end_date'] as $field) {
            if ($data[$field] !== null) $this->date($data[$field]);
        }
        if ($data['start_date'] !== null) {
            $start = new \DateTimeImmutable($data['start_date']); $end = new \DateTimeImmutable($data['end_date']);
            if ($end < $start || (int) $start->diff($end)->format('%a') > 89) throw $this->invalidResponse();
        }
        return $data;
    }

    /** New additive plan envelope; the legacy /v1 planner above remains unchanged. */
    public function planTurn(array $payload, ?AssistantTurnDeadline $deadline = null): array
    {
        $apiKey = config('services.intelligence.api_key');
        if (! ServiceApiKey::isValid($apiKey)) throw new AnalyticsConfigurationException('Assistant service request failed.');
        try {
            $response = Http::baseUrl($this->baseUrl(config('services.intelligence.base_url')))
                ->connectTimeout($deadline?->boundedTimeout((float) config('services.intelligence.connect_timeout', 2)) ?? (float) config('services.intelligence.connect_timeout', 2))
                ->timeout($deadline?->boundedTimeout((float) config('services.intelligence.request_timeout', 12)) ?? (float) config('services.intelligence.request_timeout', 12))
                ->acceptJson()->asJson()->withHeaders(['X-Service-API-Key' => $apiKey])->post('/api/v2/assistant/plan', $payload);
        } catch (AssistantTurnDeadlineExceededException $exception) { throw $exception; }
        catch (\Throwable) { $this->logTransportFailure('unknown'); throw new RuntimeException('Assistant service request failed.'); }
        if (! $response->successful()) { $this->logTransportFailure('http_status', $response->status()); throw new RuntimeException('Assistant service request failed.'); }
        try { $data = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR); }
        catch (JsonException) { throw $this->invalidResponse(); }
        if (! is_array($data) || ! is_string($data['status'] ?? null)
            || ! in_array($data['status'], ['planned','ambiguous','unsupported'], true)
            ) throw $this->invalidResponse();
        if (($data['status'] ?? null) === 'planned' && ($data['plan_type'] ?? null) === 'conversational') {
            if (array_diff(array_keys($data), ['status','plan_type','conversational_response']) !== []
                || array_diff(['status','plan_type','conversational_response'], array_keys($data)) !== []
                || ! is_string($data['conversational_response']) || trim($data['conversational_response']) === ''
                || mb_strlen($data['conversational_response']) > 500) throw $this->invalidResponse();
            return $data;
        }
        if (($data['status'] ?? null) === 'planned' && ($data['plan_type'] ?? null) === 'education') {
            if (array_diff(array_keys($data), ['status','plan_type','normalized_question']) !== []
                || array_diff(['status','plan_type'], array_keys($data)) !== []) throw $this->invalidResponse();
            if (array_key_exists('normalized_question', $data)
                && (! is_string($data['normalized_question'])
                    || trim($data['normalized_question']) === ''
                    || mb_strlen($data['normalized_question']) > 1000)) throw $this->invalidResponse();
            return $data;
        }
        if (array_diff(array_keys($data), ['status','plan_type','clarification_target','query_type','metric','start_date','end_date','periods','operations']) !== []
            || array_diff(['status','plan_type','query_type','metric','start_date','end_date','periods','operations'], array_keys($data)) !== []
            || ! is_array($data['periods']) || ! array_is_list($data['periods']) || count($data['periods']) > 4
            || ! is_array($data['operations']) || ! array_is_list($data['operations']) || count($data['operations']) > 8) throw $this->invalidResponse();
        $clarificationTarget = $data['clarification_target'] ?? null;
        if ($clarificationTarget !== null && ($data['status'] !== 'ambiguous' || $clarificationTarget !== 'period')) {
            throw $this->invalidResponse();
        }
        if ($data['status'] !== 'planned') {
            if ($data['plan_type'] !== null || $data['query_type'] !== null || $data['metric'] !== null
                || $data['start_date'] !== null || $data['end_date'] !== null || $data['periods'] !== [] || $data['operations'] !== []) throw $this->invalidResponse();
            return array_filter(['status'=>$data['status'],'clarification_target'=>$clarificationTarget], static fn ($value) => $value !== null);
        }
        if (! in_array($data['plan_type'],['legacy','analytics_operations'],true)) throw $this->invalidResponse();
        if ($data['plan_type']==='legacy' && ($data['periods']!==[] || $data['operations']!==[])) throw $this->invalidResponse();
        if ($data['plan_type']==='analytics_operations' && ($data['query_type']!==null || $data['metric']!==null || $data['start_date']!==null || $data['end_date']!==null)) throw $this->invalidResponse();
        unset($data['clarification_target']);
        return $data;
    }

    /** Log only bounded Pydantic field locations and error type identifiers. */
    private function logValidationFailure(Response $response): void
    {
        try {
            $context = [
                'event' => 'intelligence.assistant.upstream_validation_failure',
                'http_status' => 422,
            ];
            $diagnostics = $this->validationDiagnostics($response);
            if ($diagnostics['category'] !== null) {
                $context['category'] = $diagnostics['category'];
            }
            if ($diagnostics['errors'] !== null && $diagnostics['errors'] !== []) {
                $context['validation_errors'] = $diagnostics['errors'];
            }

            Log::warning('intelligence.assistant.upstream_validation_failure', $context);
        } catch (\Throwable) {
            // Diagnostics must never alter the existing safe failure behavior.
        }
    }

    /** Log fixed transport metadata only; never include request or response data. */
    private function logTransportFailure(string $category, ?int $status = null): void
    {
        try {
            $context = ['category' => in_array($category, ['connection', 'http_status', 'unknown'], true) ? $category : 'unknown'];
            if ($status !== null) {
                $context['http_status'] = $status;
            }
            Log::warning(self::TRANSPORT_FAILURE_EVENT, $context);
        } catch (\Throwable) {
            // Diagnostics must never change the safe upstream failure behavior.
        }
    }

    /** @return array{category: string|null, errors: list<array{location: list<string|int>, type: string}>|null} */
    private function validationDiagnostics(Response $response): array
    {
        $decoded = json_decode($response->body(), true);
        if (! is_array($decoded)) {
            return $this->unrecognizedDiagnostics('invalid_diagnostic_structure');
        }

        if (isset($decoded['error'])) {
            if (! is_array($decoded['error']) || ($decoded['error']['code'] ?? null) !== 'validation_error') {
                return $this->unrecognizedDiagnostics('invalid_diagnostic_structure');
            }
            $details = $decoded['error']['details'] ?? null;
        } else {
            // Support FastAPI's standard RequestValidationError body as well.
            $details = $decoded['detail'] ?? null;
        }

        if (! is_array($details) || ! array_is_list($details) || $details === []) {
            return $this->unrecognizedDiagnostics('invalid_diagnostic_structure');
        }
        $diagnostics = [];
        $category = count($details) > 20 ? 'diagnostic_limit_exceeded' : null;
        foreach (array_slice($details, 0, 20) as $detail) {
            if (! is_array($detail)) {
                $category = $this->higherPriorityDiagnosticCategory($category, 'invalid_diagnostic_structure');
                continue;
            }

            $location = $detail['location'] ?? $detail['loc'] ?? null;
            $type = $detail['type'] ?? null;
            if (! is_array($location) || ! array_is_list($location) || $location === []) {
                $category = $this->higherPriorityDiagnosticCategory($category, 'invalid_diagnostic_structure');
                continue;
            }
            if (count($location) > 12) {
                $category = $this->higherPriorityDiagnosticCategory($category, 'diagnostic_limit_exceeded');
                continue;
            }

            $locationIsValid = true;
            foreach ($location as $part) {
                if (is_int($part)) {
                    if ($part < 0 || $part > 1_000_000) {
                        $category = $this->higherPriorityDiagnosticCategory($category, 'diagnostic_limit_exceeded');
                        $locationIsValid = false;
                        break;
                    }
                } elseif (! is_string($part) || ! in_array($part, self::VALIDATION_LOCATION_FIELDS, true)) {
                    $category = $this->higherPriorityDiagnosticCategory($category, 'unknown_location_segment');
                    $locationIsValid = false;
                    break;
                }
            }

            if (! $locationIsValid) {
                continue;
            }

            if (! is_string($type)) {
                $category = $this->higherPriorityDiagnosticCategory($category, 'invalid_diagnostic_structure');
                continue;
            }

            $typeIsKnown = in_array($type, self::VALIDATION_ERROR_TYPES, true);
            if (! $typeIsKnown) {
                $category = $this->higherPriorityDiagnosticCategory($category, 'unknown_error_type');
            }

            $diagnostics[] = ['location' => $location, 'type' => $typeIsKnown ? $type : 'unknown'];
        }

        return ['category' => $category, 'errors' => $diagnostics];
    }

    private function higherPriorityDiagnosticCategory(?string $current, string $candidate): string
    {
        $priority = [
            'unknown_error_type' => 1,
            'unknown_location_segment' => 2,
            'invalid_diagnostic_structure' => 3,
            'diagnostic_limit_exceeded' => 4,
        ];

        return $current === null || $priority[$candidate] > $priority[$current] ? $candidate : $current;
    }

    /** @return array{category: string, errors: null} */
    private function unrecognizedDiagnostics(string $category): array
    {
        $safeCategories = [
            'unknown_location_segment', 'unknown_error_type', 'invalid_diagnostic_structure',
            'diagnostic_limit_exceeded',
        ];
        if (! in_array($category, $safeCategories, true)) {
            $category = 'invalid_diagnostic_structure';
        }

        return ['category' => $category, 'errors' => null];
    }

    private function baseUrl(mixed $value): string
    {
        if (! is_string($value) || $value === '' || trim($value) !== $value || filter_var($value, FILTER_VALIDATE_URL) === false) {
            throw new AnalyticsConfigurationException('Assistant service request failed.');
        }

        $parts = parse_url($value);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? ($parts['host'] ?? null) : null;
        if (! is_string($host) || $host === '' || ! in_array($scheme, ['http', 'https'], true)
            || (app()->environment('production') && $scheme !== 'https')) {
            throw new AnalyticsConfigurationException('Assistant service request failed.');
        }

        return $value;
    }

    /** @param array<string, mixed> $request */
    private function validateResponse(mixed $response, array $request): array
    {
        $data = $this->objectFields(
            $response,
            ['request_id', 'status'],
            ['language', 'facts', 'explanation', 'referenced_fact_ids', 'error_category'],
        );
        $data += [
            'language' => 'ar',
            'facts' => [],
            'explanation' => null,
            'referenced_fact_ids' => [],
            'error_category' => null,
        ];

        if (! is_string($data['request_id'])
            || preg_match(self::UUID_PATTERN, $data['request_id']) !== 1
            || ! is_string($request['request_id'] ?? null)
            || $data['request_id'] !== $request['request_id']
            || ! in_array($data['status'], ['completed', 'error'], true)
            || $data['language'] !== 'ar'
            || ! is_array($data['facts'])
            || ! array_is_list($data['facts'])
            || count($data['facts']) > 10
            || ! is_array($data['referenced_fact_ids'])
            || ! array_is_list($data['referenced_fact_ids'])
            || count($data['referenced_fact_ids']) > 10) {
            throw $this->invalidResponse();
        }

        $factIds = [];
        $facts = [];
        foreach ($data['facts'] as $fact) {
            $validatedFact = $this->fact($fact);
            if (in_array($validatedFact['fact_id'], $factIds, true)) {
                throw $this->invalidResponse();
            }
            $factIds[] = $validatedFact['fact_id'];
            $facts[] = $validatedFact;
        }
        $data['facts'] = $facts;

        foreach ($data['referenced_fact_ids'] as $factId) {
            if (! is_string($factId) || preg_match(self::FACT_ID_PATTERN, $factId) !== 1) {
                throw $this->invalidResponse();
            }
        }

        if (($request['request_type'] ?? null) === 'education') {
            if ($data['status'] === 'completed') {
                if (! is_string($data['explanation']) || trim($data['explanation']) === ''
                    || $this->textLength($data['explanation']) > 8_000 || $data['error_category'] !== null
                    || $data['facts'] !== [] || $data['referenced_fact_ids'] !== []) throw $this->invalidResponse();
            } elseif ($data['facts'] !== [] || $data['explanation'] !== null || $data['referenced_fact_ids'] !== []
                || ! is_string($data['error_category']) || ! in_array($data['error_category'], self::ERROR_CATEGORIES, true)) {
                throw $this->invalidResponse();
            }
            return $data;
        }

        if ($data['status'] === 'completed') {
            if (! is_string($data['explanation'])
                || $data['explanation'] === ''
                || $this->textLength($data['explanation']) > 8_000
                || $data['error_category'] !== null
                || $data['referenced_fact_ids'] === []
                || count($data['referenced_fact_ids']) !== count(array_unique($data['referenced_fact_ids']))) {
                throw $this->invalidResponse();
            }
            foreach ($data['referenced_fact_ids'] as $factId) {
                if (! in_array($factId, $factIds, true)) {
                    throw $this->invalidResponse();
                }
            }
        } elseif ($data['facts'] !== [] || $data['explanation'] !== null
            || $data['referenced_fact_ids'] !== []
            || ! is_string($data['error_category'])
            || ! in_array($data['error_category'], self::ERROR_CATEGORIES, true)) {
            throw $this->invalidResponse();
        }

        return $data;
    }

    private function fact(mixed $value): array
    {
        $fact = $this->objectFields($value, ['fact_id', 'fact_type', 'value'], ['unit']);
        $fact += ['unit' => null];
        if (! is_string($fact['fact_id']) || preg_match(self::FACT_ID_PATTERN, $fact['fact_id']) !== 1
            || ! is_string($fact['fact_type']) || ! in_array($fact['fact_type'], self::FACT_TYPES, true)) {
            throw $this->invalidResponse();
        }

        $fact['value'] = $this->factValue($fact['value']);
        $expectedKind = [
            'reading_count' => 'count', 'statistic' => 'statistic', 'trend' => 'trend',
            'comparison' => 'comparison', 'quality' => 'quality',
            'latest_reading' => 'latest_reading', 'reading' => 'reading', 'reading_set' => 'reading_set', 'finding' => 'finding',
            'medication_schedule'=>'medication_schedule','dose_occurrence'=>'dose_occurrence','medication_reminder'=>'medication_reminder','analytics_operation'=>'analytics_operation',
        ][$fact['fact_type']];
        if ($fact['value']['kind'] !== $expectedKind) {
            throw $this->invalidResponse();
        }

        if ($fact['unit'] !== null && (! is_string($fact['unit']) || ! in_array($fact['unit'], self::FACT_UNITS, true))) {
            throw $this->invalidResponse();
        }
        $hasNumericValue = match ($fact['fact_type']) {
            'statistic' => $fact['value']['mean'] !== null || $fact['value']['minimum'] !== null || $fact['value']['maximum'] !== null,
            'trend' => $fact['value']['delta'] !== null || $fact['value']['percent_delta'] !== null,
            'comparison' => $fact['value']['current_value'] !== null
                || $fact['value']['comparison_value'] !== null || $fact['value']['delta'] !== null,
            default => false,
        };
        if ($hasNumericValue && $fact['unit'] === null) {
            throw $this->invalidResponse();
        }

        return $fact;
    }

    private function factValue(mixed $value): array
    {
        if (! $value instanceof stdClass || ! is_string($value->kind ?? null)) {
            throw $this->invalidResponse();
        }

        $kind = $value->kind;
        return match ($kind) {
            'count' => $this->countValue($value),
            'statistic' => $this->statisticValue($value),
            'trend' => $this->trendValue($value),
            'comparison' => $this->comparisonValue($value),
            'quality' => $this->qualityValue($value),
            'latest_reading' => $this->latestReadingValue($value),
            'reading' => $this->individualReadingValue($value),
            'reading_set' => $this->readingSetValue($value),
            'finding' => $this->findingValue($value),
            'medication_schedule' => $this->medicationScheduleValue($value),
            'dose_occurrence' => $this->doseOccurrenceValue($value),
            'medication_reminder' => $this->medicationReminderValue($value),
            'analytics_operation' => $this->analyticsOperationValue($value),
            default => throw $this->invalidResponse(),
        };
    }

    private function countValue(stdClass $value): array
    {
        $data = $this->objectFields($value, ['kind', 'metric', 'value']);
        $this->integer($data['value'], 0, 1_000_000);
        $this->literal($data['kind'], 'count');
        $this->oneOf($data['metric'], self::COUNT_METRICS);

        return $data;
    }

    private function statisticValue(stdClass $value): array
    {
        $data = $this->objectFields($value, ['kind', 'metric', 'status', 'reading_count'], ['mean', 'minimum', 'maximum']);
        $data += ['mean' => null, 'minimum' => null, 'maximum' => null];
        $this->literal($data['kind'], 'statistic');
        $this->oneOf($data['metric'], self::MEASUREMENT_METRICS);
        $this->oneOf($data['status'], ['complete', 'partial', 'insufficient_data']);
        $this->integer($data['reading_count'], 0, 1_000_000);
        foreach (['mean', 'minimum', 'maximum'] as $field) {
            $this->nullable($data[$field], fn ($v) => $this->decimal($v));
        }
        if (array_filter([$data['mean'], $data['minimum'], $data['maximum']], fn ($v) => $v !== null) !== []
            && $data['reading_count'] < 2) {
            throw $this->invalidResponse();
        }

        return $data;
    }

    private function trendValue(stdClass $value): array
    {
        $data = $this->objectFields($value, ['kind', 'metric', 'status'], [
            'direction', 'delta', 'percent_delta', 'current_count', 'comparison_count',
        ]);
        $data += ['direction' => null, 'delta' => null, 'percent_delta' => null, 'current_count' => null, 'comparison_count' => null];
        $this->literal($data['kind'], 'trend');
        $this->oneOf($data['metric'], self::MEASUREMENT_METRICS);
        $this->oneOf($data['status'], ['complete', 'insufficient_data', 'not_requested']);
        $this->nullable($data['direction'], fn ($v) => $this->oneOf($v, ['increasing', 'decreasing', 'stable']));
        foreach (['delta', 'percent_delta'] as $field) {
            $this->nullable($data[$field], fn ($v) => $this->decimal($v));
        }
        foreach (['current_count', 'comparison_count'] as $field) {
            $this->nullable($data[$field], fn ($v) => $this->integer($v, 0, 1_000_000));
        }
        $hasResult = $data['direction'] !== null || $data['delta'] !== null || $data['percent_delta'] !== null;
        if ($hasResult && (($data['current_count'] ?? 0) < 2 || ($data['comparison_count'] ?? 0) < 2)) {
            throw $this->invalidResponse();
        }

        return $data;
    }

    private function comparisonValue(stdClass $value): array
    {
        $data = $this->objectFields($value, ['kind', 'metric', 'status'], [
            'current_value', 'comparison_value', 'delta', 'direction', 'current_count', 'comparison_count',
        ]);
        $data += [
            'current_value' => null, 'comparison_value' => null, 'delta' => null, 'direction' => null,
            'current_count' => null, 'comparison_count' => null,
        ];
        $this->literal($data['kind'], 'comparison');
        $this->oneOf($data['metric'], self::MEASUREMENT_METRICS);
        $this->oneOf($data['status'], ['complete', 'partial', 'insufficient_data']);
        foreach (['current_value', 'comparison_value', 'delta'] as $field) {
            $this->nullable($data[$field], fn ($v) => $this->decimal($v));
        }
        $this->nullable($data['direction'], fn ($v) => $this->oneOf($v, ['increasing', 'decreasing', 'stable']));
        foreach (['current_count', 'comparison_count'] as $field) {
            $this->nullable($data[$field], fn ($v) => $this->integer($v, 0, 1_000_000));
        }
        if (($data['current_value'] !== null && ($data['current_count'] ?? 0) < 2)
            || ($data['comparison_value'] !== null && ($data['comparison_count'] ?? 0) < 2)
            || (($data['delta'] !== null || $data['direction'] !== null)
                && (($data['current_count'] ?? 0) < 2 || ($data['comparison_count'] ?? 0) < 2))) {
            throw $this->invalidResponse();
        }

        return $data;
    }

    private function qualityValue(stdClass $value): array
    {
        $data = $this->objectFields($value, ['kind'], ['fully_missing_days', 'partial_coverage_days', 'warnings']);
        $data += ['fully_missing_days' => [], 'partial_coverage_days' => [], 'warnings' => []];
        $this->literal($data['kind'], 'quality');
        foreach (['fully_missing_days', 'partial_coverage_days'] as $field) {
            $this->list($data[$field], 90);
            foreach ($data[$field] as $day) {
                $this->date($day);
            }
            if (count($data[$field]) !== count(array_unique($data[$field]))) {
                throw $this->invalidResponse();
            }
        }
        $this->list($data['warnings'], 20);
        foreach ($data['warnings'] as $warning) {
            $this->oneOf($warning, ['incomplete_current_day', 'duplicate_timestamps', 'insufficient_data']);
        }

        return $data;
    }

    private function latestReadingValue(stdClass $value): array
    {
        $data = $this->objectFields($value, ['kind', 'measurement'], ['recorded_date','systolic','diastolic','pulse','glucose_value','unit','measured_at']);
        $this->literal($data['kind'], 'latest_reading');
        $this->oneOf($data['measurement'], ['blood_pressure', 'blood_glucose']);
        if (isset($data['recorded_date'])) { $this->date($data['recorded_date']); return $data; }
        if (! is_string($data['unit'] ?? null) || ! is_string($data['measured_at'] ?? null)
            || preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}(?:\\.\\d{1,6})?Z$/D', $data['measured_at']) !== 1) throw $this->invalidResponse();
        if ($data['measurement'] === 'blood_pressure') {
            $this->integer($data['systolic'] ?? null,1,500); $this->integer($data['diastolic'] ?? null,1,500);
            if (($data['pulse'] ?? null) !== null) $this->integer($data['pulse'],1,500);
            if ($data['unit'] !== 'mmHg' || (($data['glucose_value'] ?? null) !== null)) throw $this->invalidResponse();
        } else {
            $this->decimal($data['glucose_value'] ?? null);
            if (! in_array($data['unit'],['mg/dL','mmol/L'],true) || array_filter(array_intersect_key($data,array_flip(['systolic','diastolic','pulse'])),static fn($v)=>$v!==null) !== []) throw $this->invalidResponse();
        }

        return $data;
    }

    private function readingSetValue(stdClass $value): array
    {
        $data = $this->objectFields($value,['kind','measurement','readings','total_count','truncated']);
        $this->literal($data['kind'],'reading_set'); $this->oneOf($data['measurement'],['blood_pressure','blood_glucose']);
        $this->integer($data['total_count'],0,1_000_000);
        if (! is_bool($data['truncated'])) throw $this->invalidResponse();
        $this->list($data['readings'],10);
        foreach ($data['readings'] as $record) {
            if (! $record instanceof stdClass) throw $this->invalidResponse();
            $this->individualReadingValue((object)['kind'=>'reading',...get_object_vars($record)]);
            if (($record->measurement ?? null) !== $data['measurement']) throw $this->invalidResponse();
        }
        if ($data['truncated'] !== ($data['total_count'] > count($data['readings'])) || $data['total_count'] < count($data['readings'])) throw $this->invalidResponse();
        return $data;
    }

    private function individualReadingValue(stdClass $value): array
    {
        $data = $this->objectFields($value,['kind','measurement','unit','measured_at'],['systolic','diastolic','pulse','glucose_value']);
        $this->literal($data['kind'],'reading'); $this->oneOf($data['measurement'],['blood_pressure','blood_glucose']);
        $this->oneOf($data['unit'],['mmHg','mg/dL','mmol/L']);
        if (! is_string($data['measured_at']) || preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}(?:\\.\\d{1,6})?Z$/D',$data['measured_at']) !== 1) throw $this->invalidResponse();
        if ($data['measurement']==='blood_pressure') {
            $this->integer($data['systolic']??null,1,500); $this->integer($data['diastolic']??null,1,500);
            if (($data['pulse']??null)!==null) $this->integer($data['pulse'],1,500);
            if ($data['unit']!=='mmHg' || ($data['glucose_value']??null)!==null) throw $this->invalidResponse();
        } else {
            $this->decimal($data['glucose_value']??null);
            if (!in_array($data['unit'],['mg/dL','mmol/L'],true) || array_filter(array_intersect_key($data,array_flip(['systolic','diastolic','pulse'])),static fn($v)=>$v!==null)!==[]) throw $this->invalidResponse();
        }
        return $data;
    }

    private function medicationScheduleValue(stdClass $value): array
    {
        $fields = ['kind','medication_name','status','frequency_type','frequency_interval','scheduled_times','scheduled_days','timezone','medication_start_date','medication_end_date','effective_start_date','effective_end_date'];
        $d = $this->objectFields($value, $fields);
        $this->literal($d['kind'],'medication_schedule'); $this->oneOf($d['status'],['ACTIVE']);
        foreach (['medication_name'=>200,'frequency_type'=>40,'timezone'=>64] as $k=>$max) if (!is_string($d[$k]) || $d[$k]==='' || $this->textLength($d[$k])>$max) throw $this->invalidResponse();
        if ($d['frequency_interval']!==null) $this->integer($d['frequency_interval'],1,8760);
        $this->list($d['scheduled_times'],24); foreach($d['scheduled_times'] as $time) if(!is_string($time)||preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$time)!==1) throw $this->invalidResponse();
        $this->list($d['scheduled_days'],7); foreach($d['scheduled_days'] as $day) if(!is_string($day)||$day==='') throw $this->invalidResponse();
        foreach(['medication_start_date','effective_start_date'] as $k) $this->date($d[$k]);
        foreach(['medication_end_date','effective_end_date'] as $k) $this->nullable($d[$k],fn($v)=>$this->date($v));
        return $d;
    }

    private function doseOccurrenceValue(stdClass $value): array
    {
        $keys=['kind','medication_name','scheduled_at','timezone','status','actual_intake_at','taken_recorded_at','skipped_at','missed_at']; $d=$this->objectFields($value,$keys);
        $this->literal($d['kind'],'dose_occurrence'); $this->nullable($d['medication_name'],function($v){if(!is_string($v)||$v===''||$this->textLength($v)>200)throw $this->invalidResponse();});
        if(!is_string($d['timezone'])||$d['timezone']===''||strlen($d['timezone'])>64)throw $this->invalidResponse();
        $this->oneOf($d['status'],['SCHEDULED','DUE','MISSED','TAKEN','TAKEN_LATE','SKIPPED']);
        foreach(['scheduled_at'] as $k)$this->utcTimestamp($d[$k]); foreach(['actual_intake_at','taken_recorded_at','skipped_at','missed_at'] as $k)$this->nullable($d[$k],fn($v)=>$this->utcTimestamp($v));
        return $d;
    }

    private function medicationReminderValue(stdClass $value): array
    {
        $d=$this->objectFields($value,['kind','reminder_type','reminder_status','scheduled_for','sent_at','related_occurrence_status']);
        $this->literal($d['kind'],'medication_reminder'); $this->oneOf($d['reminder_type'],['BEFORE_DOSE','DOSE_DUE','DOSE_MISSED']);
        $this->oneOf($d['reminder_status'],['PENDING','SENT','FAILED','EXHAUSTED','SUPPRESSED']); $this->utcTimestamp($d['scheduled_for']);
        $this->nullable($d['sent_at'],fn($v)=>$this->utcTimestamp($v)); $this->nullable($d['related_occurrence_status'],fn($v)=>$this->oneOf($v,['SCHEDULED','DUE','MISSED','TAKEN','TAKEN_LATE','SKIPPED']));
        return $d;
    }

    private function analyticsOperationValue(stdClass $value): array
    {
        $d=$this->objectFields($value,['kind','operation_id','operation','metric','status','periods','data','error_code']);
        $this->literal($d['kind'],'analytics_operation');
        if (!is_string($d['operation_id']) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/D',$d['operation_id'])!==1) throw $this->invalidResponse();
        $this->oneOf($d['operation'],['aggregate','extrema','daily_series','missing_days','comparison']);
        $this->oneOf($d['metric'],['blood_glucose','blood_pressure']);
        $this->oneOf($d['status'],['completed','no_data','insufficient_data','partial','unsupported','failed']);
        $this->list($d['periods'],2);
        foreach ($d['periods'] as $period) {
            $p=$this->objectFields($period,['period_id','start_date','end_date','start_utc','end_utc','effective_end_utc']);
            foreach($p as $v) if (!is_string($v)) throw $this->invalidResponse();
            $this->date($p['start_date']); $this->date($p['end_date']);
            $this->utcTimestamp($p['start_utc']); $this->utcTimestamp($p['end_utc']); $this->utcTimestamp($p['effective_end_utc']);
        }
        if ($d['data'] !== null && !$d['data'] instanceof stdClass) throw $this->invalidResponse();
        if ($d['error_code'] !== null && !in_array($d['error_code'],['calculation_failed','unsupported_operation'],true)) throw $this->invalidResponse();
        $array=json_decode(json_encode($d,JSON_THROW_ON_ERROR),true,512,JSON_THROW_ON_ERROR);
        $scan=function($node) use (&$scan): void {
            if (!is_array($node)) return;
            foreach($node as $key=>$item) {
                if (is_string($key) && preg_match('/(?:source_ref|patient_id|reading_set_id|database_id|_row_id|(?:^|_)id)$/i',$key)===1
                    && !in_array($key,['period_id','operation_id'],true)) throw $this->invalidResponse();
                $scan($item);
            }
        };
        $scan($array['data']);
        return $array;
    }

    private function utcTimestamp(mixed $value): void
    {
        if(!is_string($value)||preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/D',$value)!==1)throw $this->invalidResponse();
        try{$date=new \DateTimeImmutable($value);}catch(\Throwable){throw $this->invalidResponse();}
        if($date->format('Y-m-d\\TH:i:s')!==substr($value,0,19))throw $this->invalidResponse();
    }

    private function findingValue(stdClass $value): array
    {
        $data = $this->objectFields($value, ['kind', 'code']);
        $this->literal($data['kind'], 'finding');
        $this->oneOf($data['code'], [
            'no_readings', 'data_insufficient', 'period_complete', 'comparison_unavailable', 'latest_reading_unavailable', 'no_medications', 'no_schedules', 'no_occurrences_in_period', 'no_reminders_in_period', 'unavailable',
        ]);

        return $data;
    }

    private function objectFields(mixed $value, array $required, array $optional = []): array
    {
        if (! $value instanceof stdClass) {
            throw $this->invalidResponse();
        }

        $properties = get_object_vars($value);
        if (array_diff($required, array_keys($properties)) !== []
            || array_diff(array_keys($properties), [...$required, ...$optional]) !== []) {
            throw $this->invalidResponse();
        }

        return $properties;
    }

    private function list(mixed $value, int $maximum): void
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > $maximum) {
            throw $this->invalidResponse();
        }
    }

    private function integer(mixed $value, int $minimum, int $maximum): void
    {
        if (! is_int($value) || $value < $minimum || $value > $maximum) {
            throw $this->invalidResponse();
        }
    }

    private function decimal(mixed $value): void
    {
        if (! is_string($value) || strlen($value) > 20 || preg_match(self::DECIMAL_PATTERN, $value) !== 1) {
            throw $this->invalidResponse();
        }
    }

    private function date(mixed $value): void
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            throw $this->invalidResponse();
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false || $date->format('Y-m-d') !== $value
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw $this->invalidResponse();
        }
    }

    private function textLength(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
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

    private function nullable(mixed $value, callable $validate): void
    {
        if ($value !== null) {
            $validate($value);
        }
    }

    private function invalidResponse(): RuntimeException
    {
        return new RuntimeException('Assistant service returned an invalid response.');
    }
}
