<?php

namespace Tests\Feature\Modules\Intelligence;

use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\HealthData\Application\HealthReadingManager;
use App\Modules\Intelligence\Application\AnalyticsApplicationService;
use App\Modules\Intelligence\Application\AnalyticsReadingRepository;
use App\Modules\Intelligence\Application\AnalyticsRequestBuilder;
use App\Modules\Intelligence\Application\AssistantFactBuilder;
use App\Modules\Intelligence\Services\AnalyticsServiceClient;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;

class AnalyticsReportTest extends TestCase
{
    private const PATIENT_ID = 42;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.intelligence.base_url' => 'http://python.test:8001',
            'services.intelligence.connect_timeout' => 2,
            'services.intelligence.request_timeout' => 12,
            'services.intelligence.api_key' => 'synthetic-test-service-key',
        ]);
        Http::preventStrayRequests();
    }

    public function test_report_runs_analytics_once_then_sends_that_result_to_assistant(): void
    {
        $this->bindAnalyticsApplication(authorized: true);
        $analyticsResponse = null;
        $assistantPayload = null;
        $analyticsCalls = $assistantCalls = 0;
        Http::fake(function (Request $request) use (&$analyticsResponse, &$assistantPayload, &$analyticsCalls, &$assistantCalls) {
            if (str_ends_with($request->url(), '/api/v1/analytics')) {
                $analyticsCalls++;
                $analyticsResponse = $this->analyticsResponse($request->data());

                return Http::response($analyticsResponse, 200);
            }

            $assistantCalls++;
            $assistantPayload = $request->data();

            return Http::response($this->completedAssistantResponse($assistantPayload), 200);
        });

        $response = $this->postJson($this->reportUrl(), ['period' => '7d', 'timezone' => 'UTC']);

        $response->assertOk()->assertJsonStructure([
            'analytics' => ['contract_version', 'request_id', 'status', 'analysis', 'metrics', 'trends'],
            'assistant_summary' => [
                'request_id', 'status', 'language', 'facts', 'explanation', 'referenced_fact_ids', 'error_category',
            ],
        ]);
        $body = $response->json();
        $this->assertSame($analyticsResponse, $body['analytics']);
        $this->assertSame('completed', $body['assistant_summary']['status']);
        $this->assertSame(1, $analyticsCalls);
        $this->assertSame(1, $assistantCalls);
        $this->assertSame(
            app(AssistantFactBuilder::class)->build($analyticsResponse),
            $assistantPayload,
        );
        $this->assertSame(['request_id', 'request_type', 'language', 'context', 'facts'], array_keys($assistantPayload));
        $cacheControlDirectives = array_map('trim', explode(',', (string) $response->headers->get('Cache-Control')));
        sort($cacheControlDirectives);
        $this->assertSame(['no-store', 'private'], $cacheControlDirectives);
        Http::assertSentCount(2);
    }

    public function test_analytics_failure_returns_existing_safe_error_and_skips_assistant(): void
    {
        $this->bindAnalyticsApplication(authorized: true);
        Http::fake(['*' => Http::response(['message' => 'private upstream detail'], 500)]);

        $response = $this->postJson($this->reportUrl(), ['period' => '7d', 'timezone' => 'UTC']);

        $response->assertStatus(502)->assertExactJson(['message' => 'Analytics service request failed.']);
        $response->assertDontSee('private upstream detail');
        Http::assertSentCount(1);
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/analytics'));
    }

    public function test_assistant_transport_failure_preserves_successful_analytics(): void
    {
        $this->bindAnalyticsApplication(authorized: true);
        $analyticsResponse = null;
        Http::fake(function (Request $request) use (&$analyticsResponse) {
            if (str_ends_with($request->url(), '/api/v1/analytics')) {
                $analyticsResponse = $this->analyticsResponse($request->data());

                return Http::response($analyticsResponse, 200);
            }

            return Http::response(['detail' => 'private assistant exception'], 503);
        });

        $response = $this->postJson($this->reportUrl(), ['period' => '7d', 'timezone' => 'UTC']);

        $response->assertOk()->assertJsonPath('analytics', $analyticsResponse)
            ->assertJsonPath('assistant_summary.status', 'error')
            ->assertJsonPath('assistant_summary.error_category', 'unavailable')
            ->assertJsonPath('assistant_summary.explanation', null);
        $response->assertDontSee('private assistant exception');
        Http::assertSentCount(2);
    }

    public function test_assistant_level_error_is_not_returned_as_a_completed_summary(): void
    {
        $this->bindAnalyticsApplication(authorized: true);
        Log::spy();
        $analyticsResponse = null;
        Http::fake(function (Request $request) use (&$analyticsResponse) {
            if (str_ends_with($request->url(), '/api/v1/analytics')) {
                $analyticsResponse = $this->analyticsResponse($request->data());

                return Http::response($analyticsResponse, 200);
            }

            $payload = $request->data();

            return Http::response([
                'request_id' => $payload['request_id'],
                'status' => 'error',
                'language' => 'ar',
                'facts' => [],
                'explanation' => null,
                'referenced_fact_ids' => [],
                'error_category' => 'disabled',
            ], 200);
        });

        $response = $this->postJson($this->reportUrl(), ['period' => '7d', 'timezone' => 'UTC']);

        $response->assertOk()->assertJsonPath('analytics', $analyticsResponse)
            ->assertJsonPath('assistant_summary.status', 'error')
            ->assertJsonPath('assistant_summary.error_category', 'disabled')
            ->assertJsonPath('assistant_summary.explanation', null);
        Http::assertSentCount(2);
        Log::shouldHaveReceived('info')->once()->with(
            'intelligence.smart_summary.response_diagnostic',
            Mockery::on(static function (array $context) use (&$analyticsResponse): bool {
                return $context['correlation_id'] === substr(hash('sha256', $analyticsResponse['request_id']), 0, 16)
                    && $context['assistant_status'] === 'error'
                    && $context['assistant_error_category'] === 'disabled'
                    && $context['request_id_matches'] === true
                    && $context['explanation_nonblank'] === false
                    && $context['facts_valid_bounded_array'] === true
                    && $context['referenced_fact_ids_valid_bounded_array'] === true
                    && $context['error_category_is_null'] === false
                    && $context['replaced_with_safe_unavailable_result'] === false
                    && ! array_key_exists('request_id', $context)
                    && ! array_key_exists('explanation', $context)
                    && ! array_key_exists('facts', $context);
            }),
        );
    }

    public function test_unauthenticated_report_request_returns_401_without_service_calls(): void
    {
        $response = $this->postJson($this->reportUrl(), ['period' => '7d', 'timezone' => 'UTC']);

        $response->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
        Http::assertNothingSent();
    }

    public function test_unauthorized_patient_access_returns_403_without_python_calls(): void
    {
        $this->bindAnalyticsApplication(authorized: false);

        $response = $this->postJson($this->reportUrl(), ['period' => '7d', 'timezone' => 'UTC']);

        $response->assertForbidden()->assertExactJson([
            'message' => 'You are not authorized to access this patient data.',
        ]);
        Http::assertNothingSent();
    }

    public function test_report_rejects_browser_supplied_facts_or_analytics_fields(): void
    {
        $this->withoutMiddleware();
        $this->actingAs(Mockery::mock(Authenticatable::class));

        foreach ([
            ['period' => '7d', 'timezone' => 'UTC', 'facts' => []],
            ['period' => '7d', 'timezone' => 'UTC', 'metrics' => ['blood_glucose' => 5]],
            ['period' => '7d', 'timezone' => 'UTC', 'analytics' => ['status' => 'complete']],
        ] as $input) {
            $response = $this->postJson($this->reportUrl(), $input);
            $response->assertUnprocessable();
        }

        Http::assertNothingSent();
    }

    public function test_existing_analytics_endpoint_still_returns_its_original_response_only(): void
    {
        $this->bindAnalyticsApplication(authorized: true);
        $analyticsResponse = null;
        Http::fake(function (Request $request) use (&$analyticsResponse) {
            $analyticsResponse = $this->analyticsResponse($request->data());

            return Http::response($analyticsResponse, 200);
        });

        $response = $this->postJson(
            '/api/v1/patient-profiles/'.self::PATIENT_ID.'/analytics',
            ['period' => '7d', 'timezone' => 'UTC'],
        );

        $response->assertOk()->assertExactJson($analyticsResponse);
        $this->assertArrayNotHasKey('assistant_summary', $response->json());
        Http::assertSentCount(1);
    }

    private function bindAnalyticsApplication(bool $authorized): void
    {
        $this->withoutMiddleware();
        $principal = Mockery::mock(Authenticatable::class);
        $this->actingAs($principal);

        $access = Mockery::mock(PatientDataAccessContract::class);
        $access->shouldReceive('allowsPatientSelfAccess')->once()->with($principal, self::PATIENT_ID)->andReturn($authorized);
        if (! $authorized) {
            $access->shouldReceive('allowsCaregiverPermission')
                ->once()->with($principal, self::PATIENT_ID, PermissionGroup::HealthDataView)->andReturnFalse();
        }

        $repository = Mockery::mock(AnalyticsReadingRepository::class);
        if ($authorized) {
            $repository->shouldReceive('bloodPressure')->once()->andReturn([]);
            $repository->shouldReceive('bloodGlucose')->once()->andReturn([]);
        } else {
            $repository->shouldNotReceive('bloodPressure');
            $repository->shouldNotReceive('bloodGlucose');
        }

        $analytics = new AnalyticsApplicationService(
            new HealthReadingManager($access, Mockery::mock(AuditRecorder::class)),
            $repository,
            new AnalyticsRequestBuilder,
            new AnalyticsServiceClient,
        );
        $this->app->instance(AnalyticsApplicationService::class, $analytics);
    }

    private function reportUrl(): string
    {
        return '/api/v1/patient-profiles/'.self::PATIENT_ID.'/analytics/report';
    }

    private function analyticsResponse(array $request): array
    {
        $analysis = $request['analysis_period'];
        $emptyStatistic = ['reading_count' => 0, 'mean' => null, 'minimum' => null, 'maximum' => null];
        $trend = ['status' => 'not_requested', 'delta' => null, 'percent_delta' => null, 'direction' => null];
        $counts = ['blood_pressure' => 0, 'blood_glucose' => 0];
        $coverage = ['fully_missing_days' => [], 'partial_coverage_days' => []];
        $excluded = ['after_as_of' => 0, 'outside_window' => 0];
        $excludedByType = ['blood_pressure' => $excluded, 'blood_glucose' => $excluded];
        $coverageByType = ['blood_pressure' => $coverage, 'blood_glucose' => $coverage];

        return [
            'contract_version' => '1',
            'algorithm_version' => '1.0.0',
            'request_id' => $request['request_id'],
            'status' => 'insufficient_data',
            'analysis' => [
                'period' => $analysis['period'], 'timezone' => $analysis['timezone'],
                'as_of' => $request['as_of'], 'current_window' => $analysis['current_window'],
                'comparison_window' => $analysis['comparison_window'],
            ],
            'summary' => ['blood_pressure' => 'insufficient_data', 'blood_glucose' => 'insufficient_data'],
            'metrics' => [
                'blood_pressure' => [
                    'reading_count' => 0, 'unit' => 'mmHg', 'systolic' => $emptyStatistic,
                    'diastolic' => $emptyStatistic, 'pulse' => $emptyStatistic,
                ],
                'blood_glucose' => [
                    'reading_count' => 0, 'unit' => 'mmol/L', 'mean' => null, 'minimum' => null,
                    'maximum' => null, 'by_context' => [
                        'fasting' => $emptyStatistic, 'after_meal' => $emptyStatistic,
                        'random' => $emptyStatistic, 'unspecified' => $emptyStatistic,
                    ],
                ],
            ],
            'time_series' => ['blood_pressure' => [], 'blood_glucose' => []],
            'trends' => ['systolic' => $trend, 'diastolic' => $trend, 'pulse' => $trend, 'blood_glucose' => $trend],
            'data_quality' => [
                'received' => ['current' => $counts, 'comparison' => $counts],
                'included' => ['current' => $counts, 'comparison' => $counts],
                'excluded' => ['current' => $excludedByType, 'comparison' => $excludedByType],
                'duplicate_timestamp_groups' => ['current' => $counts, 'comparison' => $counts],
                'duplicate_excess_readings' => ['current' => $counts, 'comparison' => $counts],
                'null_pulse_count' => ['current' => 0, 'comparison' => 0],
                'incomplete_current_day' => null,
                'day_coverage' => ['current' => $coverageByType, 'comparison' => $coverageByType],
                'warnings' => [],
            ],
            'limitations' => ['Synthetic test response.'],
        ];
    }

    private function completedAssistantResponse(array $request): array
    {
        $facts = array_map(static fn (array $fact): array => [...$fact, 'unit' => null], $request['facts']);

        return [
            'request_id' => $request['request_id'],
            'status' => 'completed',
            'language' => 'ar',
            'facts' => $facts,
            'explanation' => 'ملخص تجريبي.',
            'referenced_fact_ids' => [$facts[0]['fact_id']],
            'error_category' => null,
        ];
    }
}
