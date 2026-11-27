<?php

namespace Tests\Unit\Modules\Intelligence;

use App\Modules\Intelligence\Application\AssistantApplicationService;
use App\Modules\Intelligence\Application\AssistantFactBuilder;
use App\Modules\Intelligence\Exceptions\AnalyticsConfigurationException;
use App\Modules\Intelligence\Services\AssistantServiceClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use ReflectionNamedType;
use Tests\TestCase;

class AssistantApplicationServiceTest extends TestCase
{
    private const REQUEST_ID = 'b645fbe5-093d-4aab-ae4b-d680035f12ac';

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

    public function test_it_builds_and_sends_the_minimized_request_and_returns_completed_response_unchanged(): void
    {
        $analytics = $this->analytics();
        $expectedPayload = app(AssistantFactBuilder::class)->build($analytics);
        $response = $this->completedResponse($expectedPayload['facts'][0]['fact_id']);
        Http::fake(['*' => Http::response($response, 200)]);

        $result = app(AssistantApplicationService::class)->summarize($analytics);

        $this->assertSame($response, $result);
        Http::assertSent(static fn (Request $request): bool =>
            $request->method() === 'POST'
            && $request->url() === 'http://python.test:8001/api/v1/assistant'
            && $request->data() === $expectedPayload
        );
    }

    public function test_assistant_level_error_response_is_returned_unchanged(): void
    {
        $response = [
            'request_id' => self::REQUEST_ID,
            'status' => 'error',
            'language' => 'ar',
            'facts' => [],
            'explanation' => null,
            'referenced_fact_ids' => [],
            'error_category' => 'unavailable',
        ];
        Http::fake(['*' => Http::response($response, 200)]);

        $result = app(AssistantApplicationService::class)->summarize($this->analytics());

        $this->assertSame($response, $result);
    }

    public function test_safe_client_exception_propagates_unchanged(): void
    {
        config(['services.intelligence.api_key' => null]);
        Http::fake();

        try {
            app(AssistantApplicationService::class)->summarize($this->analytics());
            $this->fail('Expected the client configuration exception to propagate.');
        } catch (AnalyticsConfigurationException $exception) {
            $this->assertSame('Assistant service request failed.', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_fact_builder_invalid_argument_propagates_and_client_is_not_called(): void
    {
        Http::fake();

        try {
            app(AssistantApplicationService::class)->summarize(['contract_version' => 'unsupported']);
            $this->fail('Expected invalid analytics input to be rejected by the fact builder.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Validated analytics response is invalid for assistant summary generation.', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_dependencies_are_limited_to_the_fact_builder_and_assistant_client(): void
    {
        $constructor = (new \ReflectionClass(AssistantApplicationService::class))->getConstructor();
        $parameterTypes = array_map(
            static fn (\ReflectionParameter $parameter): ?string =>
                $parameter->getType() instanceof ReflectionNamedType ? $parameter->getType()->getName() : null,
            $constructor->getParameters(),
        );

        $this->assertSame([AssistantFactBuilder::class, AssistantServiceClient::class], $parameterTypes);
    }

    private function completedResponse(string $factId): array
    {
        return [
            'request_id' => self::REQUEST_ID,
            'status' => 'completed',
            'language' => 'ar',
            'facts' => [[
                'fact_id' => $factId,
                'fact_type' => 'reading_count',
                'value' => ['kind' => 'count', 'metric' => 'bp_reading_count', 'value' => 2],
                'unit' => null,
            ]],
            'explanation' => 'ملخص تجريبي.',
            'referenced_fact_ids' => [$factId],
            'error_category' => null,
        ];
    }

    private function analytics(): array
    {
        $statistic = static fn (int $count, ?string $mean, int|string|null $minimum, int|string|null $maximum): array => [
            'reading_count' => $count, 'mean' => $mean, 'minimum' => $minimum, 'maximum' => $maximum,
        ];
        $completeTrend = ['status' => 'complete', 'delta' => '1.00', 'percent_delta' => '2.50', 'direction' => 'higher'];

        return [
            'contract_version' => '1', 'algorithm_version' => '1.0.0', 'request_id' => self::REQUEST_ID,
            'status' => 'complete',
            'analysis' => [
                'period' => '7d', 'timezone' => 'Asia/Aden', 'as_of' => '2026-11-25T12:00:00Z',
                'current_window' => ['start_utc' => '2026-11-19T00:00:00Z', 'end_utc' => '2026-11-25T12:00:00Z'],
                'comparison_window' => ['start_utc' => '2026-11-12T00:00:00Z', 'end_utc' => '2026-11-19T00:00:00Z'],
            ],
            'summary' => ['blood_pressure' => 'complete', 'blood_glucose' => 'complete'],
            'metrics' => [
                'blood_pressure' => [
                    'reading_count' => 2, 'unit' => 'mmHg',
                    'systolic' => $statistic(2, '120.00', 120, 130),
                    'diastolic' => $statistic(2, '80.00', 70, 90),
                    'pulse' => $statistic(2, '70.00', 60, 80),
                ],
                'blood_glucose' => [
                    'reading_count' => 2, 'unit' => 'mmol/L',
                    'mean' => '5.50', 'minimum' => '4.00', 'maximum' => '7.00',
                    'by_context' => [
                        'fasting' => $statistic(0, null, null, null),
                        'after_meal' => $statistic(0, null, null, null),
                        'random' => $statistic(0, null, null, null),
                        'unspecified' => $statistic(2, '5.50', '4.00', '7.00'),
                    ],
                ],
            ],
            'time_series' => ['blood_pressure' => [], 'blood_glucose' => []],
            'trends' => [
                'systolic' => $completeTrend, 'diastolic' => $completeTrend,
                'pulse' => $completeTrend, 'blood_glucose' => $completeTrend,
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
                'incomplete_current_day' => null, 'warnings' => [],
            ],
            'limitations' => [],
        ];
    }
}
