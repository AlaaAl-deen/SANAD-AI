<?php

namespace Tests\Unit\Modules\Intelligence;

use App\Modules\Intelligence\Exceptions\AnalyticsProcessingTimeoutException;
use App\Modules\Intelligence\Exceptions\AnalyticsConfigurationException;
use App\Modules\Intelligence\Services\AnalyticsServiceClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class AnalyticsServiceClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.intelligence.base_url' => 'http://python.test:8001',
            'services.intelligence.connect_timeout' => 2.0,
            'services.intelligence.request_timeout' => 12.0,
            'services.intelligence.api_key' => 'synthetic-test-service-key',
        ]);
        Http::preventStrayRequests();
    }

    public function test_it_sends_contract_payload_and_returns_a_valid_contract_response(): void
    {
        $payload = $this->requestPayload();
        $expected = $this->responsePayload();
        Http::fake([
            'http://python.test:8001/api/v1/analytics' => Http::response($expected, 200),
        ]);

        $result = app(AnalyticsServiceClient::class)->analyze($payload);

        $this->assertSame($expected, $result);
        Http::assertSent(static fn (Request $request): bool =>
            $request->method() === 'POST'
            && $request->url() === 'http://python.test:8001/api/v1/analytics'
            && $request->hasHeader('Accept', 'application/json')
            && $request->hasHeader('X-Service-API-Key', 'synthetic-test-service-key')
            && $request->data() === $payload
        );
    }

    public function test_production_allows_https_service_url(): void
    {
        $this->app['env'] = 'production';
        config(['services.intelligence.base_url' => 'https://python.test:8001']);
        Http::fake([
            'https://python.test:8001/api/v1/analytics' => Http::response($this->responsePayload(), 200),
        ]);

        app(AnalyticsServiceClient::class)->analyze($this->requestPayload());

        Http::assertSent(static fn (Request $request): bool =>
            $request->url() === 'https://python.test:8001/api/v1/analytics'
            && $request->hasHeader('X-Service-API-Key', 'synthetic-test-service-key')
        );
    }

    public function test_production_rejects_http_service_url_before_sending_request(): void
    {
        $this->app['env'] = 'production';
        config(['services.intelligence.base_url' => 'http://python.test:8001']);
        Http::fake();

        try {
            app(AnalyticsServiceClient::class)->analyze($this->requestPayload());
            $this->fail('Expected production HTTP service configuration to be rejected.');
        } catch (AnalyticsConfigurationException $exception) {
            $this->assertSame('Analytics service request failed.', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_production_rejects_missing_or_malformed_service_url_before_sending_request(): void
    {
        $this->app['env'] = 'production';
        Http::fake();

        foreach ([null, '', 'python.test:8001', 'https:/path', 'https:///path', 'https://', 'https://:443'] as $baseUrl) {
            config(['services.intelligence.base_url' => $baseUrl]);

            try {
                app(AnalyticsServiceClient::class)->analyze($this->requestPayload());
                $this->fail('Expected malformed production service URL configuration to be rejected.');
            } catch (AnalyticsConfigurationException $exception) {
                $this->assertSame('Analytics service request failed.', $exception->getMessage());
            }
        }

        Http::assertNothingSent();
    }

    public function test_local_environment_allows_loopback_http_service_url(): void
    {
        $this->app['env'] = 'local';
        config(['services.intelligence.base_url' => 'http://127.0.0.1:8001']);
        Http::fake([
            'http://127.0.0.1:8001/api/v1/analytics' => Http::response($this->responsePayload(), 200),
        ]);

        app(AnalyticsServiceClient::class)->analyze($this->requestPayload());

        Http::assertSent(static fn (Request $request): bool =>
            $request->url() === 'http://127.0.0.1:8001/api/v1/analytics'
            && $request->hasHeader('X-Service-API-Key', 'synthetic-test-service-key')
        );
    }

    public function test_testing_environment_remains_compatible_with_http_service_url(): void
    {
        $this->app['env'] = 'testing';
        config(['services.intelligence.base_url' => 'http://python.test:8001']);
        Http::fake([
            'http://python.test:8001/api/v1/analytics' => Http::response($this->responsePayload(), 200),
        ]);

        app(AnalyticsServiceClient::class)->analyze($this->requestPayload());

        Http::assertSent(static fn (Request $request): bool =>
            $request->url() === 'http://python.test:8001/api/v1/analytics'
            && $request->hasHeader('X-Service-API-Key', 'synthetic-test-service-key')
        );
    }

    public function test_missing_service_api_key_fails_without_sending_an_unauthenticated_request(): void
    {
        config(['services.intelligence.api_key' => null]);

        try {
            app(AnalyticsServiceClient::class)->analyze($this->requestPayload());
            $this->fail('Expected missing service authentication configuration to fail.');
        } catch (AnalyticsConfigurationException $exception) {
            $this->assertSame('Analytics service request failed.', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_malformed_service_api_key_fails_without_sending_a_request(): void
    {
        Http::fake();

        foreach ([" synthetic-key ", "synthetic\nkey", 'synthetïc-key'] as $apiKey) {
            config(['services.intelligence.api_key' => $apiKey]);

            try {
                app(AnalyticsServiceClient::class)->analyze($this->requestPayload());
                $this->fail('Expected malformed service authentication configuration to fail.');
            } catch (AnalyticsConfigurationException $exception) {
                $this->assertSame('Analytics service request failed.', $exception->getMessage());
                $this->assertStringNotContainsString($apiKey, $exception->getMessage());
            }
        }

        Http::assertNothingSent();
    }

    public function test_mismatched_request_id_is_rejected_without_exposing_the_value(): void
    {
        $response = $this->responsePayload();
        $response['request_id'] = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

        $this->assertInvalidResponse($response);
    }

    public function test_missing_request_id_is_rejected(): void
    {
        $response = $this->responsePayload();
        unset($response['request_id']);

        $this->assertInvalidResponse($response);
    }

    public function test_malformed_request_id_is_rejected(): void
    {
        $response = $this->responsePayload();
        $response['request_id'] = 'not-a-uuid';

        $this->assertInvalidResponse($response);
    }

    public function test_mismatched_period_is_rejected(): void
    {
        $response = $this->responsePayload();
        $response['analysis']['period'] = '30d';

        $this->assertInvalidResponse($response);
    }

    public function test_mismatched_timezone_is_rejected_without_exposing_the_value(): void
    {
        $response = $this->responsePayload();
        $response['analysis']['timezone'] = 'Sensitive/UnexpectedZone';

        $this->assertInvalidResponse($response);
    }

    public function test_mismatched_as_of_instant_is_rejected(): void
    {
        $response = $this->responsePayload();
        $response['analysis']['as_of'] = '2026-11-23T00:00:01Z';

        $this->assertInvalidResponse($response);
    }

    public function test_mismatched_current_window_start_is_rejected(): void
    {
        $response = $this->responsePayload();
        $response['analysis']['current_window']['start_utc'] = '2026-11-16T00:00:00Z';

        $this->assertInvalidResponse($response);
    }

    public function test_mismatched_current_window_end_is_rejected(): void
    {
        $response = $this->responsePayload();
        $response['analysis']['current_window']['end_utc'] = '2026-11-22T00:00:00Z';

        $this->assertInvalidResponse($response);
    }

    public function test_mismatched_comparison_window_is_rejected(): void
    {
        $request = $this->requestPayloadWithComparison();
        $response = $this->responsePayload();
        $response['analysis']['comparison_window'] = [
            'start_utc' => '2026-11-09T00:00:00Z',
            'end_utc' => '2026-11-16T00:00:00Z',
        ];

        $this->assertInvalidResponse($response, $request);
    }

    public function test_null_comparison_window_is_rejected_when_comparison_was_requested(): void
    {
        $request = $this->requestPayloadWithComparison();
        $response = $this->responsePayload();
        $response['analysis']['comparison_window'] = null;

        $this->assertInvalidResponse($response, $request);
    }

    public function test_expected_null_comparison_window_is_accepted_without_comparison(): void
    {
        $this->assertSame($this->responsePayload(), $this->analyzeResponse($this->responsePayload()));
    }

    public function test_missing_echoed_analysis_metadata_is_rejected(): void
    {
        foreach ([['period'], ['timezone'], ['as_of'], ['current_window'], ['comparison_window']] as $path) {
            $response = $this->responsePayload();
            unset($response['analysis'][$path[0]]);

            $this->assertInvalidResponse($response);
        }
    }

    public function test_equivalent_utc_timestamp_representations_are_accepted(): void
    {
        $response = $this->responsePayload();
        $response['analysis']['as_of'] = '2026-11-23T00:00:00.000000+00:00';
        $response['analysis']['current_window']['start_utc'] = '2026-11-17T00:00:00.000000+00:00';
        $response['analysis']['current_window']['end_utc'] = '2026-11-23T00:00:00.000000+00:00';

        $this->assertSame($response, $this->analyzeResponse($response));
    }

    public function test_correlation_failure_message_does_not_include_mismatched_response_values(): void
    {
        $response = $this->responsePayload();
        $response['analysis']['timezone'] = 'private-sensitive-response-value';

        try {
            $this->analyzeResponse($response);
            $this->fail('Expected a response correlation failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Analytics service returned an invalid response.', $exception->getMessage());
            $this->assertStringNotContainsString('private-sensitive-response-value', $exception->getMessage());
        }
    }

    public function test_connection_timeout_is_converted_to_a_safe_failure(): void
    {
        $this->assertConnectionFailureIsSafe('cURL connection timed out: private detail');
    }

    public function test_request_timeout_is_converted_to_a_safe_failure(): void
    {
        $this->assertConnectionFailureIsSafe('cURL request timed out: private detail');
    }

    public function test_connection_failure_is_converted_to_a_safe_failure(): void
    {
        $this->assertConnectionFailureIsSafe('connection refused: private detail');
    }

    public function test_non_success_http_response_is_converted_without_exposing_its_body(): void
    {
        Http::fake([
            '*' => Http::response(['message' => 'internal credential value'], 503),
        ]);

        try {
            app(AnalyticsServiceClient::class)->analyze($this->requestPayload());
            $this->fail('Expected an unsuccessful response to fail safely.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Analytics service request failed.', $exception->getMessage());
            $this->assertStringNotContainsString('credential', $exception->getMessage());
        }
    }

    public function test_processing_timeout_code_on_http_504_throws_dedicated_safe_exception(): void
    {
        Http::fake([
            '*' => Http::response([
                'error' => [
                    'code' => 'processing_timeout',
                    'message' => 'Private timeout message.',
                    'details' => ['internal' => 'sensitive detail'],
                ],
            ], 504),
        ]);

        try {
            app(AnalyticsServiceClient::class)->analyze($this->requestPayload());
            $this->fail('Expected a processing timeout to throw its dedicated exception.');
        } catch (AnalyticsProcessingTimeoutException $exception) {
            $this->assertSame('Analytics service request failed.', $exception->getMessage());
            $this->assertStringNotContainsString('Private timeout message.', $exception->getMessage());
            $this->assertStringNotContainsString('sensitive detail', $exception->getMessage());
        }
    }

    public function test_http_504_with_different_error_code_remains_generic(): void
    {
        $this->assertGenericFailureForResponse([
            'error' => ['code' => 'internal_error', 'message' => 'Sensitive message.'],
        ], 504);
    }

    public function test_http_504_with_malformed_json_remains_generic(): void
    {
        $this->assertGenericFailureForResponse('not valid json with private content', 504);
    }

    public function test_http_504_with_missing_or_malformed_error_envelope_remains_generic(): void
    {
        $this->assertGenericFailureForResponse(['message' => 'Private upstream message.'], 504);
        $this->assertGenericFailureForResponse(['error' => 'malformed private envelope'], 504);
    }

    public function test_malformed_json_response_is_rejected_without_echoing_the_body(): void
    {
        Http::fake([
            '*' => Http::response('malformed secret response', 200),
        ]);

        try {
            app(AnalyticsServiceClient::class)->analyze($this->requestPayload());
            $this->fail('Expected malformed JSON to fail safely.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Analytics service returned an invalid response.', $exception->getMessage());
            $this->assertStringNotContainsString('secret', $exception->getMessage());
        }
    }

    public function test_unexpected_response_structure_is_rejected(): void
    {
        Http::fake([
            '*' => Http::response([
                'contract_version' => '1',
                'status' => 'complete',
            ], 200),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Analytics service returned an invalid response.');

        app(AnalyticsServiceClient::class)->analyze($this->requestPayload());
    }

    public function test_missing_required_nested_field_is_rejected(): void
    {
        $response = $this->responsePayload();
        unset($response['analysis']['current_window']['end_utc']);

        $this->assertInvalidResponse($response);
    }

    public function test_incorrect_nested_field_type_is_rejected(): void
    {
        $response = $this->responsePayload();
        $response['metrics']['blood_pressure']['systolic']['reading_count'] = '0';

        $this->assertInvalidResponse($response);
    }

    public function test_invalid_status_enum_is_rejected(): void
    {
        $response = $this->responsePayload();
        $response['summary']['blood_pressure'] = 'normal';

        $this->assertInvalidResponse($response);
    }

    public function test_invalid_nested_array_or_object_structure_is_rejected(): void
    {
        $response = $this->responsePayload();
        $response['time_series']['blood_pressure'] = ['not a day object'];

        $this->assertInvalidResponse($response);
    }

    public function test_invalid_calendar_date_in_utc_timestamp_is_rejected(): void
    {
        $response = $this->responsePayload();
        $response['analysis']['as_of'] = '2026-02-30T12:00:00Z';

        $this->assertInvalidResponse($response);
    }

    public function test_year_zero_in_utc_timestamp_is_rejected(): void
    {
        $response = $this->responsePayload();
        $response['analysis']['as_of'] = '0000-01-01T00:00:00Z';

        $this->assertInvalidResponse($response);
    }

    public function test_invalid_hour_in_utc_timestamp_is_rejected(): void
    {
        $response = $this->responsePayload();
        $response['analysis']['as_of'] = '2026-11-23T24:00:00Z';

        $this->assertInvalidResponse($response);
    }

    public function test_invalid_minute_in_utc_timestamp_is_rejected(): void
    {
        $response = $this->responsePayload();
        $response['analysis']['as_of'] = '2026-11-23T12:60:00Z';

        $this->assertInvalidResponse($response);
    }

    public function test_invalid_second_in_utc_timestamp_is_rejected(): void
    {
        $response = $this->responsePayload();
        $response['analysis']['as_of'] = '2026-11-23T12:00:60Z';

        $this->assertInvalidResponse($response);
    }

    public function test_valid_utc_timestamp_with_z_is_accepted(): void
    {
        $response = $this->responsePayload();
        $response['analysis']['as_of'] = '2026-11-23T12:34:56.123456Z';
        $request = $this->requestPayload();
        $request['as_of'] = $response['analysis']['as_of'];

        $this->assertSame($response, $this->analyzeResponse($response, $request));
    }

    public function test_valid_zero_offset_timestamp_with_offset_is_accepted(): void
    {
        $response = $this->responsePayload();
        $response['analysis']['as_of'] = '2026-11-23T12:34:56+00:00';
        $request = $this->requestPayload();
        $request['as_of'] = $response['analysis']['as_of'];

        $this->assertSame($response, $this->analyzeResponse($response, $request));
    }

    public function test_non_zero_timezone_offset_is_rejected(): void
    {
        $response = $this->responsePayload();
        $response['analysis']['as_of'] = '2026-11-23T12:34:56+01:00';

        $this->assertInvalidResponse($response);
    }

    public function test_integer_statistic_accepts_both_bounds_as_integers(): void
    {
        $response = $this->responsePayload();
        $response['metrics']['blood_pressure']['systolic']['minimum'] = 1;
        $response['metrics']['blood_pressure']['systolic']['maximum'] = 65_535;

        $this->assertSame($response, $this->analyzeResponse($response));
    }

    public function test_integer_statistic_rejects_missing_minimum(): void
    {
        $response = $this->responsePayload();
        unset($response['metrics']['blood_pressure']['systolic']['minimum']);

        $this->assertInvalidResponse($response);
    }

    public function test_integer_statistic_rejects_missing_maximum(): void
    {
        $response = $this->responsePayload();
        unset($response['metrics']['blood_pressure']['systolic']['maximum']);

        $this->assertInvalidResponse($response);
    }

    public function test_diastolic_statistic_rejects_missing_minimum(): void
    {
        $response = $this->responsePayload();
        unset($response['metrics']['blood_pressure']['diastolic']['minimum']);

        $this->assertInvalidResponse($response);
    }

    public function test_pulse_statistic_rejects_missing_maximum(): void
    {
        $response = $this->responsePayload();
        unset($response['metrics']['blood_pressure']['pulse']['maximum']);

        $this->assertInvalidResponse($response);
    }

    public function test_integer_statistic_accepts_both_bounds_as_null(): void
    {
        $response = $this->responsePayload();
        $response['metrics']['blood_pressure']['systolic']['minimum'] = null;
        $response['metrics']['blood_pressure']['systolic']['maximum'] = null;

        $this->assertSame($response, $this->analyzeResponse($response));
    }

    public function test_integer_statistic_accepts_one_null_and_one_integer_bound(): void
    {
        $response = $this->responsePayload();
        $response['metrics']['blood_pressure']['systolic']['minimum'] = null;
        $response['metrics']['blood_pressure']['systolic']['maximum'] = 120;

        $this->assertSame($response, $this->analyzeResponse($response));
    }

    public function test_integer_statistic_rejects_non_integer_bounds(): void
    {
        $response = $this->responsePayload();
        $response['metrics']['blood_pressure']['systolic']['minimum'] = '1';

        $this->assertInvalidResponse($response);
    }

    public function test_integer_statistic_rejects_fractional_bounds(): void
    {
        $response = $this->responsePayload();
        $response['metrics']['blood_pressure']['systolic']['maximum'] = 120.5;

        $this->assertInvalidResponse($response);
    }

    public function test_integer_statistic_rejects_bounds_below_one(): void
    {
        $response = $this->responsePayload();
        $response['metrics']['blood_pressure']['systolic']['minimum'] = 0;

        $this->assertInvalidResponse($response);
    }

    public function test_integer_statistic_rejects_bounds_above_maximum(): void
    {
        $response = $this->responsePayload();
        $response['metrics']['blood_pressure']['systolic']['maximum'] = 65_536;

        $this->assertInvalidResponse($response);
    }

    public function test_nullable_fields_accept_null_when_contract_allows(): void
    {
        $valid = $this->responsePayload();
        $valid['analysis']['comparison_window'] = null;
        $valid['metrics']['blood_glucose']['mean'] = null;
        $valid['trends']['systolic']['delta'] = null;
        $valid['trends']['systolic']['percent_delta'] = null;
        $valid['trends']['systolic']['direction'] = null;
        $this->assertSame($valid, $this->analyzeResponse($valid));
    }

    public function test_non_nullable_fields_reject_null(): void
    {
        $invalid = $this->responsePayload();
        $invalid['analysis']['timezone'] = null;
        $this->assertInvalidResponse($invalid);
    }

    public function test_unknown_additive_top_level_fields_are_accepted_and_discarded(): void
    {
        $response = $this->responsePayload();
        $response['future_optional_summary'] = ['opaque' => 'value'];

        $result = $this->analyzeResponse($response);

        $this->assertArrayNotHasKey('future_optional_summary', $result);
        $this->assertSame($this->responsePayload(), $result);
    }

    public function test_invalid_known_field_is_rejected_even_with_unknown_additive_field(): void
    {
        $response = $this->responsePayload();
        $response['contract_version'] = '2';
        $response['future_optional_summary'] = ['opaque' => 'value'];

        $this->assertInvalidResponse($response);
    }

    private function assertConnectionFailureIsSafe(string $internalMessage): void
    {
        Http::fake(static function () use ($internalMessage): never {
            throw new ConnectionException($internalMessage);
        });

        try {
            app(AnalyticsServiceClient::class)->analyze($this->requestPayload());
            $this->fail('Expected a connection failure to fail safely.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Analytics service request failed.', $exception->getMessage());
            $this->assertStringNotContainsString('private detail', $exception->getMessage());
        }
    }

    private function assertGenericFailureForResponse(mixed $body, int $status): void
    {
        Http::fake(['*' => Http::response($body, $status)]);

        try {
            app(AnalyticsServiceClient::class)->analyze($this->requestPayload());
            $this->fail('Expected a generic upstream failure.');
        } catch (AnalyticsProcessingTimeoutException $exception) {
            $this->fail('Unexpectedly classified the upstream response as a processing timeout.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Analytics service request failed.', $exception->getMessage());
        }
    }

    /** @param array<string, mixed> $response */
    private function assertInvalidResponse(array $response, ?array $request = null): void
    {
        $exception = null;
        try {
            $this->analyzeResponse($response, $request);
        } catch (RuntimeException $caught) {
            $exception = $caught;
        }

        $this->assertInstanceOf(RuntimeException::class, $exception, 'Expected an invalid response to be rejected.');
        $this->assertSame('Analytics service returned an invalid response.', $exception->getMessage());
    }

    /** @param array<string, mixed> $response
     *  @return array<string, mixed>
     */
    private function analyzeResponse(array $response, ?array $payload = null): array
    {
        Http::fake(['*' => Http::response($response, 200)]);

        return app(AnalyticsServiceClient::class)->analyze($payload ?? $this->requestPayload());
    }

    /** @return array<string, mixed> */
    private function requestPayloadWithComparison(): array
    {
        $payload = $this->requestPayload();
        $payload['analysis_period']['comparison_window'] = [
            'start_utc' => '2026-11-10T00:00:00Z',
            'end_utc' => '2026-11-17T00:00:00Z',
        ];
        $payload['comparison_readings'] = [
            'blood_pressure_readings' => [],
            'blood_glucose_readings' => [],
        ];

        return $payload;
    }

    /** @return array<string, mixed> */
    private function requestPayload(): array
    {
        return [
            'contract_version' => '1',
            'request_id' => 'b645fbe5-093d-4aab-ae4b-d680035f12ac',
            'as_of' => '2026-11-23T00:00:00Z',
            'analysis_period' => [
                'period' => '7d',
                'timezone' => 'UTC',
                'start_date' => null,
                'end_date' => null,
                'current_window' => [
                    'start_utc' => '2026-11-17T00:00:00Z',
                    'end_utc' => '2026-11-23T00:00:00Z',
                ],
                'comparison_window' => null,
            ],
            'current_readings' => [
                'blood_pressure_readings' => [],
                'blood_glucose_readings' => [],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function responsePayload(): array
    {
        $emptyIntStatistic = ['reading_count' => 0, 'mean' => null, 'minimum' => null, 'maximum' => null];
        $emptyGlucoseStatistic = ['reading_count' => 0, 'mean' => null, 'minimum' => null, 'maximum' => null];
        $emptyTrend = ['status' => 'not_requested', 'delta' => null, 'percent_delta' => null, 'direction' => null];
        $emptyCoverage = ['fully_missing_days' => [], 'partial_coverage_days' => []];

        return [
            'contract_version' => '1',
            'algorithm_version' => '1.0.0',
            'request_id' => 'b645fbe5-093d-4aab-ae4b-d680035f12ac',
            'status' => 'insufficient_data',
            'analysis' => [
                'period' => '7d', 'timezone' => 'UTC', 'as_of' => '2026-11-23T00:00:00Z',
                'current_window' => ['start_utc' => '2026-11-17T00:00:00Z', 'end_utc' => '2026-11-23T00:00:00Z'],
                'comparison_window' => null,
            ],
            'summary' => ['blood_pressure' => 'insufficient_data', 'blood_glucose' => 'insufficient_data'],
            'metrics' => [
                'blood_pressure' => [
                    'reading_count' => 0, 'unit' => 'mmHg',
                    'systolic' => $emptyIntStatistic, 'diastolic' => $emptyIntStatistic, 'pulse' => $emptyIntStatistic,
                ],
                'blood_glucose' => [
                    'reading_count' => 0, 'unit' => 'mmol/L', 'mean' => null, 'minimum' => null, 'maximum' => null,
                    'by_context' => [
                        'fasting' => $emptyGlucoseStatistic,
                        'after_meal' => $emptyGlucoseStatistic,
                        'random' => $emptyGlucoseStatistic,
                        'unspecified' => $emptyGlucoseStatistic,
                    ],
                ],
            ],
            'time_series' => ['blood_pressure' => [], 'blood_glucose' => []],
            'trends' => [
                'systolic' => $emptyTrend, 'diastolic' => $emptyTrend,
                'pulse' => $emptyTrend, 'blood_glucose' => $emptyTrend,
            ],
            'data_quality' => [
                'received' => ['current' => ['blood_pressure' => 0, 'blood_glucose' => 0], 'comparison' => ['blood_pressure' => 0, 'blood_glucose' => 0]],
                'included' => ['current' => ['blood_pressure' => 0, 'blood_glucose' => 0], 'comparison' => ['blood_pressure' => 0, 'blood_glucose' => 0]],
                'excluded' => [
                    'current' => ['blood_pressure' => ['after_as_of' => 0, 'outside_window' => 0], 'blood_glucose' => ['after_as_of' => 0, 'outside_window' => 0]],
                    'comparison' => ['blood_pressure' => ['after_as_of' => 0, 'outside_window' => 0], 'blood_glucose' => ['after_as_of' => 0, 'outside_window' => 0]],
                ],
                'duplicate_timestamp_groups' => [
                    'current' => ['blood_pressure' => 0, 'blood_glucose' => 0],
                    'comparison' => ['blood_pressure' => 0, 'blood_glucose' => 0],
                ],
                'duplicate_excess_readings' => [
                    'current' => ['blood_pressure' => 0, 'blood_glucose' => 0],
                    'comparison' => ['blood_pressure' => 0, 'blood_glucose' => 0],
                ],
                'null_pulse_count' => ['current' => 0, 'comparison' => 0],
                'incomplete_current_day' => null,
                'day_coverage' => [
                    'current' => ['blood_pressure' => $emptyCoverage, 'blood_glucose' => $emptyCoverage],
                    'comparison' => ['blood_pressure' => $emptyCoverage, 'blood_glucose' => $emptyCoverage],
                ],
                'warnings' => [],
            ],
            'limitations' => [
                'This response summarizes supplied measurements and does not diagnose or recommend treatment.',
            ],
        ];
    }
}
