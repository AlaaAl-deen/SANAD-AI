<?php

namespace Tests\Unit\Modules\Intelligence;

use App\Modules\Intelligence\Exceptions\AnalyticsConfigurationException;
use App\Modules\Intelligence\Exceptions\AnalyticsProcessingTimeoutException;
use App\Modules\Intelligence\Services\AnalyticsV2ResponseValidator;
use App\Modules\Intelligence\Services\AnalyticsV2ServiceClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

final class AnalyticsV2ServiceClientTest extends TestCase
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

    public function test_it_posts_the_v2_payload_with_internal_auth_and_validates_response(): void
    {
        $payload = $this->requestPayload();
        $expected = $this->responsePayload();
        Http::fake(['http://python.test:8001/api/v2/analytics' => Http::response($expected, 200)]);

        $result = app(AnalyticsV2ServiceClient::class)->analyze($payload, []);

        $this->assertSame($expected, $result);
        Http::assertSent(static fn (Request $request): bool =>
            $request->method() === 'POST'
            && $request->url() === 'http://python.test:8001/api/v2/analytics'
            && $request->hasHeader('Accept', 'application/json')
            && $request->hasHeader('X-Service-API-Key', 'synthetic-test-service-key')
            && $request->data() === $payload
        );
    }

    public function test_production_requires_https_and_uses_the_same_private_key(): void
    {
        $this->app['env'] = 'production';
        config(['services.intelligence.base_url' => 'https://python.test:8001']);
        Http::fake(['https://python.test:8001/api/v2/analytics' => Http::response($this->responsePayload(), 200)]);

        app(AnalyticsV2ServiceClient::class)->analyze($this->requestPayload(), []);
        Http::assertSent(static fn (Request $request): bool =>
            $request->url() === 'https://python.test:8001/api/v2/analytics'
            && $request->hasHeader('X-Service-API-Key', 'synthetic-test-service-key')
        );

        config(['services.intelligence.base_url' => 'http://python.test:8001']);
        Http::fake();
        try {
            app(AnalyticsV2ServiceClient::class)->analyze($this->requestPayload(), []);
            $this->fail('Expected production HTTP to be rejected.');
        } catch (AnalyticsConfigurationException $exception) {
            $this->assertSame('Analytics service request failed.', $exception->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_missing_or_malformed_service_key_fails_closed(): void
    {
        Http::fake();
        foreach ([null, ' key ', "key\nvalue", 'non-ascii-ك'] as $key) {
            config(['services.intelligence.api_key' => $key]);
            try {
                app(AnalyticsV2ServiceClient::class)->analyze($this->requestPayload(), []);
                $this->fail('Expected invalid credentials to be rejected.');
            } catch (AnalyticsConfigurationException $exception) {
                $this->assertSame('Analytics service request failed.', $exception->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_mismatched_request_id_and_malformed_response_are_rejected_safely(): void
    {
        $response = $this->responsePayload();
        $response['request_id'] = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        Http::fake(['http://python.test:8001/api/v2/analytics' => Http::response($response, 200)]);
        $this->assertInvalidResponse();

        Http::fake(['http://python.test:8001/api/v2/analytics' => Http::response('not-json', 200)]);
        $this->assertInvalidResponse();
    }

    public function test_response_must_account_for_each_expected_operation_and_status(): void
    {
        $response = $this->responsePayload();
        $response['results'][0]['operation_id'] = 'other_operation';
        Http::fake(['http://python.test:8001/api/v2/analytics' => Http::response($response, 200)]);
        $this->assertInvalidResponse();

        $response = $this->responsePayload();
        $response['status'] = 'failed';
        Http::fake(['http://python.test:8001/api/v2/analytics' => Http::response($response, 200)]);
        $this->assertInvalidResponse();
    }

    public function test_contradictory_no_data_and_insufficient_data_results_are_rejected(): void
    {
        foreach (['no_data', 'insufficient_data'] as $status) {
            $response = $this->responsePayload();
            $response['results'][0]['status'] = $status;
            Http::fake(['http://python.test:8001/api/v2/analytics' => Http::response($response, 200)]);
            $this->assertInvalidResponse();
        }
    }

    public function test_duplicate_result_operation_ids_are_rejected(): void
    {
        $payload = $this->requestPayload();
        $payload['operations'][] = [
            'operation_id' => 'op_second', 'operation' => 'aggregate', 'metric' => 'blood_glucose',
            'period_id' => 'period_current', 'reading_set_id' => 'set_current',
        ];
        $response = $this->responsePayload($payload);
        $response['results'][] = $response['results'][0];
        Http::fake(['http://python.test:8001/api/v2/analytics' => Http::response($response, 200)]);

        try {
            app(AnalyticsV2ServiceClient::class)->analyze($payload, []);
            $this->fail('Expected duplicate operation results to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Analytics service returned an invalid response.', $exception->getMessage());
        }
    }

    public function test_extremum_source_reference_must_resolve_in_the_current_request(): void
    {
        $payload = $this->requestPayload();
        $payload['operations'] = [[
            'operation_id' => 'op_extrema', 'operation' => 'extrema', 'metric' => 'blood_glucose',
            'period_id' => 'period_current', 'reading_set_id' => 'set_current',
        ]];
        $response = $this->responsePayload($payload, [
            'kind' => 'extrema', 'metric' => 'blood_glucose', 'period_id' => 'period_current',
            'source_reading_count' => 1,
            'glucose_minimum' => ['value' => '5.20', 'measured_at' => '2026-11-20T08:00:00Z', 'source_ref' => 'opaque_ref_000001'],
            'glucose_maximum' => ['value' => '5.20', 'measured_at' => '2026-11-20T08:00:00Z', 'source_ref' => 'opaque_ref_000001'],
            'blood_pressure' => null,
        ]);
        Http::fake(['http://python.test:8001/api/v2/analytics' => Http::response($response, 200)]);
        $this->assertInvalidResponse($payload, []);

        Http::fake(['http://python.test:8001/api/v2/analytics' => Http::response($response, 200)]);
        $mapped = app(AnalyticsV2ServiceClient::class)->analyze($payload, ['opaque_ref_000001' => [
            'metric'=>'blood_glucose','measured_at'=>'2026-11-20T08:00:00.000000Z','value'=>'5.20','unit'=>'mmol/L',
        ]]);
        $this->assertSame('opaque_ref_000001', $mapped['results'][0]['data']['glucose_minimum']['source_ref']);

        Http::fake(['http://python.test:8001/api/v2/analytics' => Http::response($response, 200)]);
        $this->assertInvalidResponse($payload, ['opaque_ref_000001'=>[
            'metric'=>'blood_glucose','measured_at'=>'2026-11-20T08:00:00Z','value'=>'9.99','unit'=>'mmol/L',
        ]]);
    }

    public function test_python_half_even_glucose_extrema_values_are_accepted(): void
    {
        foreach ([
            ['70', '3.88'],
            ['110', '6.10'],
            ['69.99', '3.88'],
            ['70.01', '3.89'],
            ['109.99', '6.10'],
            ['110.01', '6.11'],
        ] as [$sourceValue, $canonicalValue]) {
            [$payload, $response, $sourceMap] = $this->glucoseExtremaFixture($sourceValue, $canonicalValue);
            $decoded = json_decode(json_encode($response, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
            $mapped = (new AnalyticsV2ResponseValidator)->validate($decoded, $payload, $sourceMap);

            $this->assertSame($canonicalValue, $mapped['results'][0]['data']['glucose_minimum']['value']);
            $this->assertSame($canonicalValue, $mapped['results'][0]['data']['glucose_maximum']['value']);
        }

        [$payload, $response, $sourceMap] = $this->glucoseExtremaFixture('70', '3.88');
        Http::fake(['http://python.test:8001/api/v2/analytics' => Http::response($response, 200)]);
        $mapped = app(AnalyticsV2ServiceClient::class)->analyze($payload, $sourceMap);
        $this->assertSame('3.88', $mapped['results'][0]['data']['glucose_maximum']['value']);
    }

    public function test_half_up_glucose_tie_value_is_rejected_as_a_source_mismatch(): void
    {
        [$payload, $response, $sourceMap] = $this->glucoseExtremaFixture('70', '3.89');
        Http::fake(['http://python.test:8001/api/v2/analytics' => Http::response($response, 200)]);

        try {
            app(AnalyticsV2ServiceClient::class)->analyze($payload, $sourceMap);
            $this->fail('Expected a non-Python rounding result to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Analytics service returned an invalid response.', $exception->getMessage());
        }
    }

    public function test_blood_pressure_extrema_source_validation_remains_unchanged(): void
    {
        $payload = $this->requestPayload();
        $payload['reading_sets'][0]['blood_glucose_readings'] = [];
        $payload['reading_sets'][0]['blood_pressure_readings'] = [[
            'source_ref' => 'opaque_ref_000001', 'measured_at' => '2026-11-20T08:00:00Z',
            'systolic' => 120, 'diastolic' => 80, 'pulse' => 64, 'unit' => 'mmHg',
        ]];
        $payload['operations'] = [[
            'operation_id' => 'op_extrema', 'operation' => 'extrema', 'metric' => 'blood_pressure',
            'period_id' => 'period_current', 'reading_set_id' => 'set_current',
        ]];
        $reading = ['value' => 120, 'measured_at' => '2026-11-20T08:00:00Z', 'source_ref' => 'opaque_ref_000001'];
        $response = $this->responsePayload($payload, [
            'kind' => 'extrema', 'metric' => 'blood_pressure', 'period_id' => 'period_current',
            'source_reading_count' => 1,
            'glucose_minimum' => null, 'glucose_maximum' => null,
            'blood_pressure' => [
                'systolic_minimum' => $reading, 'systolic_maximum' => $reading,
                'diastolic_minimum' => ['value' => 80, 'measured_at' => $reading['measured_at'], 'source_ref' => $reading['source_ref']],
                'diastolic_maximum' => ['value' => 80, 'measured_at' => $reading['measured_at'], 'source_ref' => $reading['source_ref']],
                'pulse_minimum' => ['value' => 64, 'measured_at' => $reading['measured_at'], 'source_ref' => $reading['source_ref']],
                'pulse_maximum' => ['value' => 64, 'measured_at' => $reading['measured_at'], 'source_ref' => $reading['source_ref']],
            ],
        ]);
        Http::fake(['http://python.test:8001/api/v2/analytics' => Http::response($response, 200)]);

        $mapped = app(AnalyticsV2ServiceClient::class)->analyze($payload, ['opaque_ref_000001' => [
            'metric' => 'blood_pressure', 'measured_at' => '2026-11-20T08:00:00.000000Z',
            'systolic' => 120, 'diastolic' => 80, 'pulse' => 64, 'unit' => 'mmHg',
        ]]);

        $this->assertSame(120, $mapped['results'][0]['data']['blood_pressure']['systolic_maximum']['value']);
        $this->assertSame(80, $mapped['results'][0]['data']['blood_pressure']['diastolic_minimum']['value']);
    }

    public function test_python_processing_timeout_is_preserved_as_a_safe_typed_failure(): void
    {
        Http::fake(['http://python.test:8001/api/v2/analytics' => Http::response([
            'error' => ['code' => 'processing_timeout', 'message' => 'private detail'],
        ], 504)]);
        try {
            app(AnalyticsV2ServiceClient::class)->analyze($this->requestPayload(), []);
            $this->fail('Expected processing timeout.');
        } catch (AnalyticsProcessingTimeoutException $exception) {
            $this->assertStringNotContainsString('private detail', $exception->getMessage());
        }
    }

    public function test_effective_window_accepts_as_of_microseconds(): void
    {
        $payload=$this->requestPayload();
        $payload['as_of']='2026-11-23T00:00:00.123456Z';
        $payload['periods'][0]['window']['end_utc']='2026-11-24T00:00:00Z';
        $response=$this->responsePayload($payload);
        $response['results'][0]['periods'][0]['end_utc']='2026-11-24T00:00:00Z';
        $response['results'][0]['periods'][0]['effective_end_utc']=$payload['as_of'];
        Http::fake(['http://python.test:8001/api/v2/analytics'=>Http::response($response,200)]);
        $result=app(AnalyticsV2ServiceClient::class)->analyze($payload,[]);
        $this->assertSame($payload['as_of'],$result['results'][0]['periods'][0]['effective_end_utc']);
    }

    private function assertInvalidResponse(?array $payload = null, array $sourceMap = []): void
    {
        Http::fake(['http://python.test:8001/api/v2/analytics' => Http::response(
            $this->responsePayload($payload), 200,
        )]);
        try {
            app(AnalyticsV2ServiceClient::class)->analyze($payload ?? $this->requestPayload(), $sourceMap);
            $this->fail('Expected malformed V2 response to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Analytics service returned an invalid response.', $exception->getMessage());
        }
    }

    private function requestPayload(): array
    {
        return [
            'contract_version' => '2',
            'request_id' => 'b645fbe5-093d-4aab-ae4b-d680035f12ac',
            'as_of' => '2026-11-23T00:00:00Z',
            'timezone' => 'Asia/Aden',
            'periods' => [[
                'period_id' => 'period_current',
                'window' => ['start_utc' => '2026-11-20T00:00:00Z', 'end_utc' => '2026-11-23T00:00:00Z'],
            ]],
            'reading_sets' => [[
                'reading_set_id' => 'set_current', 'period_id' => 'period_current',
                'blood_pressure_readings' => [],
                'blood_glucose_readings' => [[
                    'source_ref' => 'opaque_ref_000001', 'measured_at' => '2026-11-20T08:00:00Z',
                    'value' => '5.20', 'unit' => 'mmol/L', 'context' => 'unspecified',
                ]],
            ]],
            'operations' => [[
                'operation_id' => 'op_aggregate', 'operation' => 'aggregate', 'metric' => 'blood_glucose',
                'period_id' => 'period_current', 'reading_set_id' => 'set_current',
            ]],
        ];
    }

    private function glucoseExtremaFixture(string $sourceValue, string $canonicalValue): array
    {
        $payload = $this->requestPayload();
        $payload['reading_sets'][0]['blood_glucose_readings'][0]['value'] = $sourceValue;
        $payload['reading_sets'][0]['blood_glucose_readings'][0]['unit'] = 'mg/dL';
        $payload['operations'] = [[
            'operation_id' => 'op_extrema', 'operation' => 'extrema', 'metric' => 'blood_glucose',
            'period_id' => 'period_current', 'reading_set_id' => 'set_current',
        ]];
        $item = [
            'value' => $canonicalValue,
            'measured_at' => '2026-11-20T08:00:00Z',
            'source_ref' => 'opaque_ref_000001',
        ];
        $response = $this->responsePayload($payload, [
            'kind' => 'extrema', 'metric' => 'blood_glucose', 'period_id' => 'period_current',
            'source_reading_count' => 1,
            'glucose_minimum' => $item, 'glucose_maximum' => $item, 'blood_pressure' => null,
        ]);
        $sourceMap = ['opaque_ref_000001' => [
            'metric' => 'blood_glucose', 'measured_at' => '2026-11-20T08:00:00.000000Z',
            'value' => $sourceValue, 'unit' => 'mg/dL', 'context' => 'unspecified',
        ]];

        return [$payload, $response, $sourceMap];
    }

    private function responsePayload(?array $request = null, ?array $data = null): array
    {
        $request ??= $this->requestPayload();
        return [
            'contract_version' => '2', 'algorithm_version' => '2.0.0',
            'request_id' => $request['request_id'], 'status' => 'completed',
            'results' => [[
                'operation_id' => $request['operations'][0]['operation_id'],
                'operation' => $request['operations'][0]['operation'],
                'metric' => $request['operations'][0]['metric'],
                'periods' => [[
                    'period_id' => 'period_current', 'start_utc' => '2026-11-20T00:00:00Z',
                    'end_utc' => '2026-11-23T00:00:00Z', 'effective_end_utc' => '2026-11-23T00:00:00Z',
                ]],
                'status' => 'completed',
                'data' => $data ?? [
                    'kind' => 'aggregate', 'metric' => 'blood_glucose', 'period_id' => 'period_current',
                    'reading_count' => 1, 'unit' => 'mmol/L',
                    'glucose' => ['reading_count' => 1, 'mean' => '5.20', 'minimum' => '5.20', 'maximum' => '5.20'],
                    'blood_pressure' => null,
                ],
                'error' => null,
            ]],
        ];
    }
}
