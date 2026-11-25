<?php

namespace Tests\Feature\Modules\Intelligence;

use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\HealthData\Application\HealthReadingManager;
use App\Modules\Intelligence\Application\AnalyticsApplicationService;
use App\Modules\Intelligence\Application\AnalyticsReadingRepository;
use App\Modules\Intelligence\Application\AnalyticsRequestBuilder;
use App\Modules\Intelligence\Exceptions\AnalyticsConfigurationException;
use App\Modules\Intelligence\Exceptions\AnalyticsResourceLimitException;
use App\Modules\Intelligence\Services\AnalyticsServiceClient;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Http;
use LogicException;
use Mockery;
use Tests\TestCase;
use Throwable;

class AnalyticsProcessingTimeoutTest extends TestCase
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

    public function test_unauthenticated_request_returns_safe_http_401(): void
    {
        $response = $this->postJson('/api/v1/patient-profiles/'.self::PATIENT_ID.'/analytics', [
            'period' => '7d',
            'timezone' => 'UTC',
        ]);

        $response->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_recognized_processing_timeout_returns_safe_http_504(): void
    {
        Http::fake(['*' => Http::response([
            'error' => [
                'code' => 'processing_timeout',
                'message' => 'Sensitive Python exception detail.',
                'details' => ['payload' => 'private data'],
            ],
        ], 504)]);

        $response = $this->postAnalytics();

        $response->assertStatus(504)->assertExactJson([
            'message' => 'Analytics service request failed.',
        ]);
        $response->assertDontSee('Sensitive Python exception detail.')
            ->assertDontSee('private data');
    }

    public function test_generic_upstream_failure_remains_safe_http_502(): void
    {
        Http::fake(['*' => Http::response([
            'error' => ['code' => 'internal_error', 'message' => 'Sensitive Python exception detail.'],
        ], 500)]);

        $response = $this->postAnalytics();

        $response->assertStatus(502)->assertExactJson([
            'message' => 'Analytics service request failed.',
        ]);
        $response->assertDontSee('Sensitive Python exception detail.');
    }

    public function test_authenticated_user_without_patient_access_receives_safe_http_403(): void
    {
        $response = $this->postAnalytics(authorized: false);

        $response->assertForbidden()->assertExactJson([
            'message' => 'You are not authorized to access this patient data.',
        ]);
    }

    public function test_resource_limit_exception_returns_safe_http_413(): void
    {
        $response = $this->postAnalytics(repositoryFailure: new AnalyticsResourceLimitException('private resource detail'));

        $response->assertStatus(413)->assertExactJson([
            'message' => 'The analytics request exceeds supported limits.',
        ]);
        $response->assertDontSee('private resource detail');
    }

    public function test_invalid_period_selection_returns_safe_http_422(): void
    {
        $response = $this->postAnalytics(
            input: [
                'period' => 'custom',
                'timezone' => 'UTC',
                'start_date' => '9999-01-01',
                'end_date' => '9999-01-01',
            ],
            invokeApplication: false,
        );

        $message = 'The selected analytics period is invalid or unsupported.';
        $response->assertUnprocessable()->assertExactJson([
            'message' => $message,
            'errors' => ['period' => [$message]],
        ]);
    }

    public function test_configuration_exception_returns_generic_http_500(): void
    {
        $response = $this->postAnalytics(
            repositoryFailure: new AnalyticsConfigurationException('private configuration value'),
        );

        $response->assertServerError()->assertExactJson([
            'message' => 'Unable to process the analytics request.',
        ]);
        $response->assertDontSee('private configuration value');
    }

    public function test_unexpected_internal_exception_returns_generic_http_500(): void
    {
        $response = $this->postAnalytics(
            repositoryFailure: new LogicException('sensitive internal exception detail'),
        );

        $response->assertServerError()->assertExactJson([
            'message' => 'Unable to process the analytics request.',
        ]);
        $response->assertDontSee('sensitive internal exception detail');
    }

    private function postAnalytics(
        bool $authorized = true,
        ?Throwable $repositoryFailure = null,
        array $input = ['period' => '7d', 'timezone' => 'UTC'],
        bool $invokeApplication = true,
    )
    {
        $this->withoutMiddleware();
        $principal = Mockery::mock(Authenticatable::class);
        $this->actingAs($principal);

        $access = Mockery::mock(PatientDataAccessContract::class);
        if ($invokeApplication) {
            $access->shouldReceive('allowsPatientSelfAccess')
                ->once()
                ->with($principal, self::PATIENT_ID)
                ->andReturn($authorized);
            if (! $authorized) {
                $access->shouldReceive('allowsCaregiverPermission')
                    ->once()
                    ->with($principal, self::PATIENT_ID, PermissionGroup::HealthDataView)
                    ->andReturnFalse();
            }
        }
        $manager = new HealthReadingManager($access, Mockery::mock(AuditRecorder::class));

        $repository = Mockery::mock(AnalyticsReadingRepository::class);
        if ($invokeApplication) {
            if (! $authorized) {
                $repository->shouldNotReceive('bloodPressure');
                $repository->shouldNotReceive('bloodGlucose');
            } elseif ($repositoryFailure !== null) {
                $repository->shouldReceive('bloodPressure')->once()->andThrow($repositoryFailure);
            } else {
                $repository->shouldReceive('bloodPressure')->once()->andReturn([]);
                $repository->shouldReceive('bloodGlucose')->once()->andReturn([]);
            }
        }

        $this->app->instance(AnalyticsApplicationService::class, new AnalyticsApplicationService(
            $manager,
            $repository,
            new AnalyticsRequestBuilder,
            new AnalyticsServiceClient,
        ));

        return $this->postJson('/api/v1/patient-profiles/'.self::PATIENT_ID.'/analytics', $input);
    }
}
