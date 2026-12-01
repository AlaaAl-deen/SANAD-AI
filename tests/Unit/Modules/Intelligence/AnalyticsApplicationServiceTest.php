<?php

namespace Tests\Unit\Modules\Intelligence;

use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\HealthData\Application\HealthReadingManager;
use App\Modules\HealthData\Models\BloodGlucoseReading;
use App\Modules\HealthData\Models\BloodPressureReading;
use App\Modules\Intelligence\Application\AnalyticsApplicationService;
use App\Modules\Intelligence\Application\AnalyticsReadingRepository;
use App\Modules\Intelligence\Application\AnalyticsRequestBuilder;
use App\Modules\Intelligence\Exceptions\AnalyticsProcessingTimeoutException;
use App\Modules\Intelligence\Exceptions\AnalyticsServiceException;
use App\Modules\Intelligence\Services\AnalyticsServiceClient;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Mockery;
use Tests\TestCase;

class AnalyticsApplicationServiceTest extends TestCase
{
    private const PATIENT_ID = 42;

    private const AS_OF = '2026-11-23T09:00:00Z';

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(self::AS_OF);
        config([
            'services.intelligence.base_url' => 'http://python.test:8001',
            'services.intelligence.connect_timeout' => 2,
            'services.intelligence.request_timeout' => 12,
            'services.intelligence.api_key' => 'synthetic-test-service-key',
        ]);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_patient_self_access_is_authorized_before_target_scoped_retrieval(): void
    {
        $events = [];
        $principal = Mockery::mock(Authenticatable::class);
        $access = Mockery::mock(PatientDataAccessContract::class);
        $access->shouldReceive('allowsPatientSelfAccess')->once()->with($principal, self::PATIENT_ID)
            ->andReturnUsing(static function () use (&$events): bool {
                $events[] = 'authorized';

                return true;
            });
        $manager = new HealthReadingManager($access, Mockery::mock(AuditRecorder::class));
        $repository = Mockery::mock(AnalyticsReadingRepository::class);
        $repository->shouldReceive('bloodPressure')->once()->withArgs(function ($id, $start, $end) use (&$events): bool {
            $events[] = 'pressure retrieval';

            return $id === self::PATIENT_ID;
        })->andReturn($this->readingSet());
        $repository->shouldReceive('bloodGlucose')->once()->withArgs(function ($id) use (&$events): bool {
            $events[] = 'glucose retrieval';

            return $id === self::PATIENT_ID;
        })->andReturn($this->readingSet());

        $this->fakeSuccess();
        $service = $this->service($manager, $repository);
        $result = $service->analyze($principal, self::PATIENT_ID, ['period' => '7d', 'timezone' => 'Asia/Riyadh']);

        $this->assertSame(['authorized', 'pressure retrieval', 'glucose retrieval'], $events);
        $this->assertSame(array_keys($this->validResponse()), array_keys($result));
        $this->assertArrayNotHasKey('request_build', $result);
        $this->assertArrayNotHasKey('omissions', $result);
    }

    public function test_caregiver_access_uses_health_data_view_permission(): void
    {
        $principal = Mockery::mock(Authenticatable::class);
        $access = Mockery::mock(PatientDataAccessContract::class);
        $access->shouldReceive('allowsPatientSelfAccess')->once()->with($principal, self::PATIENT_ID)->andReturnFalse();
        $access->shouldReceive('allowsCaregiverPermission')->once()->with($principal, self::PATIENT_ID, PermissionGroup::HealthDataView)->andReturnTrue();
        $repository = $this->emptyRepository();

        $this->fakeSuccess();
        $result = $this->service(new HealthReadingManager($access, Mockery::mock(AuditRecorder::class)), $repository)
            ->analyze($principal, self::PATIENT_ID, ['period' => '7d', 'timezone' => 'UTC']);

        $this->assertSame('insufficient_data', $result['status']);
    }

    public function test_unauthorized_caregiver_is_rejected_before_retrieval(): void
    {
        $principal = Mockery::mock(Authenticatable::class);
        $access = Mockery::mock(PatientDataAccessContract::class);
        $access->shouldReceive('allowsPatientSelfAccess')->once()->andReturnFalse();
        $access->shouldReceive('allowsCaregiverPermission')->once()->with($principal, self::PATIENT_ID, PermissionGroup::HealthDataView)->andReturnFalse();
        $repository = Mockery::mock(AnalyticsReadingRepository::class);

        $this->expectException(AuthorizationException::class);
        $this->service(new HealthReadingManager($access, Mockery::mock(AuditRecorder::class)), $repository)
            ->analyze($principal, self::PATIENT_ID, ['period' => '7d', 'timezone' => 'UTC']);
    }

    public function test_as_of_is_serialized_as_the_same_utc_instant_with_microseconds(): void
    {
        $frozenInstant = '2026-11-23T22:30:00.123456Z';
        CarbonImmutable::setTestNow($frozenInstant);
        $principal = $this->selfPrincipal();
        $repository = $this->emptyRepository();

        $this->fakeSuccess();
        $this->service($this->authorizedManager($principal), $repository)
            ->analyze($principal, self::PATIENT_ID, ['period' => '7d', 'timezone' => 'UTC'], turnAsOf: new DateTimeImmutable($frozenInstant));

        Http::assertSent(static fn (Request $request): bool => $request->data()['as_of'] === '2026-11-23T22:30:00.123456Z'
            && (new DateTimeImmutable($request->data()['as_of']))->format('U.u')
                === (new DateTimeImmutable($frozenInstant))->format('U.u')
            && $request->data()['analysis_period']['current_window']['end_utc'] === '2026-11-23T22:30:00.123456Z'
        );
    }

    public function test_supplied_turn_as_of_is_used_even_if_a_later_clock_time_is_observed(): void
    {
        $turnAsOf = new DateTimeImmutable('2026-11-23T09:00:00.123456Z');
        CarbonImmutable::setTestNow('2026-11-23T12:00:00Z');
        $principal = $this->selfPrincipal();
        $repository = Mockery::mock(AnalyticsReadingRepository::class);
        $repository->shouldReceive('bloodPressure')->once()->withArgs(fn ($id, $start, $end): bool =>
            $id === self::PATIENT_ID && $end->format('Y-m-d\\TH:i:s.u\\Z') === '2026-11-23T09:00:00.123456Z'
        )->andReturn([
            $this->pressure('2026-11-23T09:00:00.123455Z'),
            $this->pressure('2026-11-23T09:00:00.123456Z'),
            $this->pressure('2026-11-23T09:00:00.123457Z'),
        ]);
        $repository->shouldReceive('bloodGlucose')->once()->withArgs(fn ($id, $start, $end): bool =>
            $id === self::PATIENT_ID && $end->format('Y-m-d\\TH:i:s.u\\Z') === '2026-11-23T09:00:00.123456Z'
        )->andReturn([]);

        $this->fakeSuccess();
        $this->service($this->authorizedManager($principal), $repository)->analyze(
            $principal,
            self::PATIENT_ID,
            ['period' => 'custom', 'timezone' => 'Asia/Aden', 'start_date' => '2026-11-23', 'end_date' => '2026-11-23'],
            turnAsOf: $turnAsOf,
        );

        Http::assertSent(static function (Request $request): bool {
            $data = $request->data();
            return $data['as_of'] === '2026-11-23T09:00:00.123456Z'
                && $data['analysis_period']['current_window']['end_utc'] === '2026-11-23T09:00:00.123456Z'
                && array_column($data['current_readings']['blood_pressure_readings'], 'measured_at')
                    === ['2026-11-23T09:00:00.123455Z'];
        });
    }

    public function test_preset_period_uses_selected_timezone_date_when_it_differs_from_utc_date(): void
    {
        CarbonImmutable::setTestNow('2026-11-23T22:30:00Z');
        $zone = new \DateTimeZone('Asia/Aden');
        $this->assertSame('2026-11-24', (new DateTimeImmutable('2026-11-23T22:30:00Z'))->setTimezone($zone)->format('Y-m-d'));

        $principal = $this->selfPrincipal();
        $repository = Mockery::mock(AnalyticsReadingRepository::class);
        $repository->shouldReceive('bloodPressure')->once()->withArgs(fn ($id, $start, $end): bool => $id === self::PATIENT_ID
            && $start->format('Y-m-d\\TH:i:s\\Z') === '2026-11-17T21:00:00Z'
            && $end->format('Y-m-d\\TH:i:s\\Z') === '2026-11-24T21:00:00Z'
        )->andReturn([]);
        $repository->shouldReceive('bloodGlucose')->once()->andReturn([]);

        $this->fakeSuccess();
        $this->service($this->authorizedManager($principal), $repository)
            ->analyze($principal, self::PATIENT_ID, ['period' => '7d', 'timezone' => 'Asia/Aden']);

        Http::assertSent(static fn (Request $request): bool => $request->data()['analysis_period']['timezone'] === 'Asia/Aden'
            && $request->data()['analysis_period']['current_window'] === [
                'start_utc' => '2026-11-17T21:00:00.000000Z',
                'end_utc' => '2026-11-23T22:30:00.000000Z',
            ]
            && $request->data()['as_of'] === '2026-11-23T22:30:00.000000Z'
        );
    }

    public function test_custom_period_crossing_selected_local_date_is_clipped_at_same_as_of_instant(): void
    {
        CarbonImmutable::setTestNow('2026-11-23T22:30:00Z');
        $principal = $this->selfPrincipal();
        $repository = Mockery::mock(AnalyticsReadingRepository::class);
        $repository->shouldReceive('bloodPressure')->once()->withArgs(fn ($id, $start, $end): bool => $id === self::PATIENT_ID
            && $start->format('Y-m-d\\TH:i:s\\Z') === '2026-11-22T21:00:00Z'
            && $end->format('Y-m-d\\TH:i:s\\Z') === '2026-11-24T21:00:00Z'
        )->andReturn([]);
        $repository->shouldReceive('bloodGlucose')->once()->andReturn([]);

        $this->fakeSuccess();
        $this->service($this->authorizedManager($principal), $repository)->analyze(
            $principal,
            self::PATIENT_ID,
            ['period' => 'custom', 'timezone' => 'Asia/Aden', 'start_date' => '2026-11-23', 'end_date' => '2026-11-24'],
        );

        Http::assertSent(static fn (Request $request): bool => $request->data()['analysis_period']['start_date'] === '2026-11-23'
            && $request->data()['analysis_period']['end_date'] === '2026-11-24'
            && $request->data()['analysis_period']['current_window'] === [
                'start_utc' => '2026-11-22T21:00:00.000000Z',
                'end_utc' => '2026-11-23T22:30:00.000000Z',
            ]
            && $request->data()['as_of'] === '2026-11-23T22:30:00.000000Z'
        );
    }

    public function test_as_of_boundary_readings_are_excluded_before_the_v1_request_is_built(): void
    {
        $asOf = '2026-11-23T09:00:00.500000Z';
        CarbonImmutable::setTestNow($asOf);
        $principal = $this->selfPrincipal();
        $repository = Mockery::mock(AnalyticsReadingRepository::class);
        $repository->shouldReceive('bloodPressure')->once()->withArgs(fn ($id, $start, $effectiveEnd): bool => $id === self::PATIENT_ID
            && $effectiveEnd->format('Y-m-d\\TH:i:s.u\\Z') === $asOf
        )->andReturn([
            $this->pressure('2026-11-23T09:00:00.499999Z'),
            $this->pressure($asOf),
            $this->pressure('2026-11-23T09:00:00.500001Z'),
            $this->pressure('2026-11-24T00:00:00Z'),
        ]);
        $repository->shouldReceive('bloodGlucose')->once()->withArgs(fn ($id, $start, $effectiveEnd): bool =>
            $effectiveEnd->format('Y-m-d\\TH:i:s.u\\Z') === $asOf
        )->andReturn([]);

        $this->fakeSuccess();
        $this->service($this->authorizedManager($principal), $repository)
            ->analyze($principal, self::PATIENT_ID, ['period' => '7d', 'timezone' => 'UTC'], turnAsOf: new DateTimeImmutable($asOf));

        Http::assertSent(static function (Request $request) use ($asOf): bool {
            $readings = $request->data()['current_readings']['blood_pressure_readings'];

            return $request->data()['as_of'] === $asOf
                && $request->data()['analysis_period']['current_window']['end_utc'] === $asOf
                && count($readings) === 1
                && $readings[0]['measured_at'] === '2026-11-23T09:00:00.499999Z';
        });
    }

    public function test_retrieval_uses_effective_current_range_and_excludes_post_as_of_readings(): void
    {
        $principal = $this->selfPrincipal();
        $repository = Mockery::mock(AnalyticsReadingRepository::class);
        $repository->shouldReceive('bloodPressure')->once()->withArgs(function ($id, $start, $end): bool {
            return $id === self::PATIENT_ID
                && $start->format('Y-m-d\TH:i:s\Z') === '2026-11-16T21:00:00Z'
                && $end->format('Y-m-d\\TH:i:s.u\\Z') === '2026-11-23T09:00:00.000000Z';
        })->andReturn($this->readingSet([
            $this->pressure('2026-11-16T21:00:00Z', pulse: null),
            $this->pressure(self::AS_OF, pulse: 75),
            $this->pressure('2026-11-23T10:00:00Z', pulse: null),
            $this->pressure('2026-11-23T21:00:00Z', pulse: 90),
        ]));
        $repository->shouldReceive('bloodGlucose')->once()->withArgs(fn ($id, $start, $end): bool =>
            $id === self::PATIENT_ID && $end->format('Y-m-d\\TH:i:s.u\\Z') === '2026-11-23T09:00:00.000000Z'
        )->andReturn($this->readingSet());

        $this->fakeSuccess();
        $this->service($this->authorizedManager($principal), $repository)
            ->analyze($principal, self::PATIENT_ID, ['period' => '7d', 'timezone' => 'Asia/Riyadh'], turnAsOf: new DateTimeImmutable(self::AS_OF));

        Http::assertSent(static function (Request $request): bool {
            $pressure = $request->data()['current_readings']['blood_pressure_readings'];

            return count($pressure) === 1
                && $pressure[0] === [
                    'measured_at' => '2026-11-16T21:00:00.000000Z',
                    'systolic' => 120, 'diastolic' => 80, 'pulse' => null, 'unit' => 'mmHg',
                ];
        });
    }

    public function test_comparison_retrieval_uses_validated_previous_elapsed_window_without_legacy_configuration(): void
    {
        $principal = $this->selfPrincipal();
        $repository = Mockery::mock(AnalyticsReadingRepository::class);
        $repository->shouldReceive('bloodPressure')->once()->withArgs(fn ($id, $start, $end): bool => $id === self::PATIENT_ID
            && $start->format('Y-m-d\TH:i:s\Z') === '2026-11-16T21:00:00Z'
            && $end->format('Y-m-d\TH:i:s\Z') === '2026-11-23T21:00:00Z'
        )->andReturn($this->readingSet());
        $repository->shouldReceive('bloodPressure')->once()->withArgs(fn ($id, $start, $end): bool => $id === self::PATIENT_ID
            && $start->format('Y-m-d\TH:i:s\Z') === '2026-11-10T09:00:00Z'
            && $end->format('Y-m-d\TH:i:s\Z') === '2026-11-16T21:00:00Z'
        )->andReturn($this->readingSet([
            $this->pressure('2026-11-10T09:00:00Z'),
            $this->pressure('2026-11-16T21:00:00Z'),
        ]));
        $repository->shouldReceive('bloodGlucose')->once()->withArgs(fn ($id, $start, $end): bool => $id === self::PATIENT_ID
            && $start->format('Y-m-d\TH:i:s\Z') === '2026-11-16T21:00:00Z'
            && $end->format('Y-m-d\TH:i:s\Z') === '2026-11-23T21:00:00Z'
        )->andReturn($this->readingSet());
        $repository->shouldReceive('bloodGlucose')->once()->withArgs(fn ($id, $start, $end): bool => $id === self::PATIENT_ID
            && $start->format('Y-m-d\TH:i:s\Z') === '2026-11-10T09:00:00Z'
            && $end->format('Y-m-d\TH:i:s\Z') === '2026-11-16T21:00:00Z'
        )->andReturn($this->readingSet([
            $this->glucose('2026-11-10T09:00:00Z', '5.125', 'mmol/L', 'fasting'),
            $this->glucose('2026-11-16T21:00:00Z', '6.000', 'mmol/L', 'fasting'),
        ]));

        $this->fakeSuccess();
        $this->service($this->authorizedManager($principal), $repository)->analyze(
            $principal,
            self::PATIENT_ID,
            ['period' => '7d', 'timezone' => 'Asia/Riyadh', 'include_comparison' => true],
        );

        Http::assertSent(static function (Request $request): bool {
            $data = $request->data();

            return $data['analysis_period']['comparison_window'] === [
                'start_utc' => '2026-11-10T09:00:00.000000Z',
                'end_utc' => '2026-11-16T21:00:00.000000Z',
            ]
                && $data['comparison_readings']['blood_pressure_readings'][0]['measured_at'] === '2026-11-10T09:00:00.000000Z'
                && count($data['comparison_readings']['blood_pressure_readings']) === 1
                && $data['comparison_readings']['blood_glucose_readings'][0]['measured_at'] === '2026-11-10T09:00:00.000000Z'
                && count($data['comparison_readings']['blood_glucose_readings']) === 1;
        });
    }

    public function test_custom_future_end_is_clipped_for_analysis_but_retrieval_keeps_future_period_readings(): void
    {
        $principal = $this->selfPrincipal();
        $repository = Mockery::mock(AnalyticsReadingRepository::class);
        $repository->shouldReceive('bloodPressure')->once()->withArgs(fn ($id, $start, $end): bool => $id === self::PATIENT_ID
            && $start->format('Y-m-d\\TH:i:s\\Z') === '2026-11-22T00:00:00Z'
            && $end->format('Y-m-d\\TH:i:s\\Z') === '2026-11-26T00:00:00Z'
        )->andReturn($this->readingSet([$this->pressure('2026-11-24T01:00:00Z')]));
        $repository->shouldReceive('bloodGlucose')->once()->andReturn($this->readingSet());

        $this->fakeSuccess();
        $this->service($this->authorizedManager($principal), $repository)->analyze(
            $principal,
            self::PATIENT_ID,
            ['period' => 'custom', 'timezone' => 'UTC', 'start_date' => '2026-11-22', 'end_date' => '2026-11-25'],
        );

        Http::assertSent(static fn (Request $request): bool => $request->data()['analysis_period']['start_date'] === '2026-11-22'
            && $request->data()['analysis_period']['end_date'] === '2026-11-25'
            && $request->data()['analysis_period']['current_window']['end_utc'] === '2026-11-23T09:00:00.000000Z'
            && $request->data()['current_readings']['blood_pressure_readings'][0]['measured_at'] === '2026-11-24T01:00:00.000000Z'
        );
    }

    public function test_dst_period_boundaries_use_local_calendar_midnights(): void
    {
        CarbonImmutable::setTestNow('2026-03-10T12:00:00Z');
        $principal = $this->selfPrincipal();
        $repository = Mockery::mock(AnalyticsReadingRepository::class);
        $repository->shouldReceive('bloodPressure')->once()->withArgs(fn ($id, $start, $end): bool => $id === self::PATIENT_ID
            && $start->format('Y-m-d\\TH:i:s\\Z') === '2026-03-04T05:00:00Z'
            && $end->format('Y-m-d\\TH:i:s\\Z') === '2026-03-11T04:00:00Z'
        )->andReturn($this->readingSet());
        $repository->shouldReceive('bloodGlucose')->once()->andReturn($this->readingSet());

        $this->fakeSuccess();
        $this->service($this->authorizedManager($principal), $repository)
            ->analyze($principal, self::PATIENT_ID, ['period' => '7d', 'timezone' => 'America/New_York']);

        Http::assertSent(static fn (Request $request): bool => $request->data()['analysis_period']['current_window'] === [
            'start_utc' => '2026-03-04T05:00:00.000000Z',
            'end_utc' => '2026-03-10T12:00:00.000000Z',
        ]
        );
    }

    public function test_empty_reading_arrays_are_always_supplied(): void
    {
        $principal = $this->selfPrincipal();
        $this->fakeSuccess();
        $this->service($this->authorizedManager($principal), $this->emptyRepository())
            ->analyze($principal, self::PATIENT_ID, ['period' => '7d', 'timezone' => 'UTC']);

        Http::assertSent(static fn (Request $request): bool => $request->data()['current_readings'] === [
            'blood_pressure_readings' => [],
            'blood_glucose_readings' => [],
        ] && ! array_key_exists('comparison_readings', $request->data())
        );
    }

    public function test_glucose_decimal_string_context_unit_and_safe_field_mapping(): void
    {
        $principal = $this->selfPrincipal();
        $repository = Mockery::mock(AnalyticsReadingRepository::class);
        $repository->shouldReceive('bloodPressure')->once()->andReturn($this->readingSet());
        $repository->shouldReceive('bloodGlucose')->once()->andReturn($this->readingSet([
            $this->glucose('2026-11-23T11:00:00+03:00', '5.125', 'mg/dL', 'after_meal'),
        ]));

        $this->fakeSuccess();
        $this->service($this->authorizedManager($principal), $repository)
            ->analyze($principal, self::PATIENT_ID, ['period' => '7d', 'timezone' => 'UTC']);

        $data = Http::recorded()->first()[0]->data();
        $this->assertSame([
            'measured_at' => '2026-11-23T08:00:00.000000Z',
            'value' => '5.125', 'unit' => 'mg/dL', 'context' => 'after_meal',
        ], $data['current_readings']['blood_glucose_readings'][0] ?? null);
        $encoded = json_encode($data);
        $this->assertStringNotContainsString('patient_id', $encoded);
        $this->assertStringNotContainsString('recorded_by', $encoded);
        $this->assertStringNotContainsString('private note', $encoded);
        $this->assertStringNotContainsString('corrections', $encoded);
    }

    public function test_invalid_unresolvable_timestamps_are_excluded_and_counted(): void
    {
        $builder = new AnalyticsRequestBuilder;
        $build = $builder->build(
            requestId: 'b645fbe5-093d-4aab-ae4b-d680035f12ac',
            asOf: new DateTimeImmutable(self::AS_OF),
            selection: ['period' => '7d', 'timezone' => 'UTC', 'start_date' => null, 'end_date' => null],
            currentWindow: ['start_utc' => new DateTimeImmutable('2026-11-17T00:00:00Z'), 'end_utc' => new DateTimeImmutable(self::AS_OF)],
            currentReadingEnd: new DateTimeImmutable('2026-11-24T00:00:00Z'),
            comparisonWindow: null,
            currentPressure: [$this->pressure('2026-02-30 08:00:00')], currentGlucose: [], comparisonPressure: null, comparisonGlucose: null,
        );

        $this->assertSame([], $build['payload']['current_readings']['blood_pressure_readings']);
        $this->assertSame(1, $build['omissions']['unresolvable_timestamps']['blood_pressure']);
    }

    public function test_resolved_utc_datetime_is_serialized_without_legacy_timezone_reinterpretation(): void
    {
        config(['services.health_data.legacy_timezone' => 'America/New_York']);
        $build = (new AnalyticsRequestBuilder)->build(
            requestId: 'b645fbe5-093d-4aab-ae4b-d680035f12ac',
            asOf: new DateTimeImmutable(self::AS_OF),
            selection: ['period' => 'custom', 'timezone' => 'UTC', 'start_date' => '2026-11-02', 'end_date' => '2026-11-02'],
            currentWindow: ['start_utc' => new DateTimeImmutable('2026-11-02T00:00:00Z'), 'end_utc' => new DateTimeImmutable('2026-11-03T00:00:00Z')],
            currentReadingEnd: new DateTimeImmutable('2026-11-03T00:00:00Z'),
            comparisonWindow: null,
            currentPressure: [$this->pressure('2026-11-02 08:30:00')],
            currentGlucose: [], comparisonPressure: null, comparisonGlucose: null,
        );

        $this->assertSame('2026-11-02T08:30:00.000000Z', $build['payload']['current_readings']['blood_pressure_readings'][0]['measured_at']);
    }

    public function test_request_builder_omits_unresolved_rows_from_both_measurement_sets(): void
    {
        $build = (new AnalyticsRequestBuilder)->build(
            requestId: 'b645fbe5-093d-4aab-ae4b-d680035f12ac',
            asOf: new DateTimeImmutable(self::AS_OF),
            selection: ['period' => '7d', 'timezone' => 'UTC', 'start_date' => null, 'end_date' => null],
            currentWindow: ['start_utc' => new DateTimeImmutable('2026-11-17T00:00:00Z'), 'end_utc' => new DateTimeImmutable(self::AS_OF)],
            currentReadingEnd: new DateTimeImmutable('2026-11-24T00:00:00Z'),
            comparisonWindow: null,
            currentPressure: [
                $this->pressure('2026-11-20 08:00:00', timestampStatus: 'resolved'),
                $this->pressure('2026-11-20 09:00:00', timestampStatus: 'unresolved'),
            ],
            currentGlucose: [
                $this->glucose('2026-11-20 08:00:00', '5.1', 'mmol/L', 'fasting', timestampStatus: 'resolved'),
                $this->glucose('2026-11-20 09:00:00', '5.2', 'mmol/L', 'fasting', timestampStatus: 'unresolved'),
            ],
            comparisonPressure: null,
            comparisonGlucose: null,
        );

        $this->assertCount(1, $build['payload']['current_readings']['blood_pressure_readings']);
        $this->assertSame('2026-11-20T08:00:00.000000Z', $build['payload']['current_readings']['blood_pressure_readings'][0]['measured_at']);
        $this->assertCount(1, $build['payload']['current_readings']['blood_glucose_readings']);
        $this->assertSame('2026-11-20T08:00:00.000000Z', $build['payload']['current_readings']['blood_glucose_readings'][0]['measured_at']);
    }

    public function test_repository_filters_unresolved_rows_patient_ids_and_utc_period_boundaries(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        Schema::create('blood_pressure_readings', static function ($table): void {
            $table->increments('id');
            $table->unsignedBigInteger('patient_id');
            $table->unsignedInteger('systolic');
            $table->unsignedInteger('diastolic');
            $table->unsignedInteger('pulse')->nullable();
            $table->string('unit');
            $table->dateTime('measured_at');
            $table->string('timestamp_status');
        });
        Schema::create('blood_glucose_readings', static function ($table): void {
            $table->increments('id');
            $table->unsignedBigInteger('patient_id');
            $table->decimal('value', 8, 3);
            $table->string('unit');
            $table->string('context');
            $table->dateTime('measured_at');
            $table->string('timestamp_status');
        });

        try {
            DB::table('blood_pressure_readings')->insert([
                ['patient_id' => self::PATIENT_ID, 'systolic' => 120, 'diastolic' => 80, 'pulse' => 70, 'unit' => 'mmHg', 'measured_at' => '2026-11-20 08:00:00', 'timestamp_status' => 'resolved'],
                ['patient_id' => self::PATIENT_ID, 'systolic' => 130, 'diastolic' => 85, 'pulse' => 72, 'unit' => 'mmHg', 'measured_at' => '2026-11-20 09:00:00', 'timestamp_status' => 'unresolved'],
                ['patient_id' => self::PATIENT_ID, 'systolic' => 140, 'diastolic' => 90, 'pulse' => 75, 'unit' => 'mmHg', 'measured_at' => '2026-11-16 23:59:59', 'timestamp_status' => 'resolved'],
                ['patient_id' => self::PATIENT_ID, 'systolic' => 145, 'diastolic' => 92, 'pulse' => 76, 'unit' => 'mmHg', 'measured_at' => '2026-11-24 00:00:00', 'timestamp_status' => 'resolved'],
                ['patient_id' => self::PATIENT_ID + 1, 'systolic' => 150, 'diastolic' => 95, 'pulse' => 78, 'unit' => 'mmHg', 'measured_at' => '2026-11-20 10:00:00', 'timestamp_status' => 'resolved'],
            ]);
            DB::table('blood_glucose_readings')->insert([
                ['patient_id' => self::PATIENT_ID, 'value' => '5.100', 'unit' => 'mmol/L', 'context' => 'fasting', 'measured_at' => '2026-11-20 08:00:00', 'timestamp_status' => 'resolved'],
                ['patient_id' => self::PATIENT_ID, 'value' => '5.200', 'unit' => 'mmol/L', 'context' => 'fasting', 'measured_at' => '2026-11-20 09:00:00', 'timestamp_status' => 'unresolved'],
                ['patient_id' => self::PATIENT_ID, 'value' => '5.300', 'unit' => 'mmol/L', 'context' => 'fasting', 'measured_at' => '2026-11-16 23:59:59', 'timestamp_status' => 'resolved'],
                ['patient_id' => self::PATIENT_ID, 'value' => '5.350', 'unit' => 'mmol/L', 'context' => 'fasting', 'measured_at' => '2026-11-24 00:00:00', 'timestamp_status' => 'resolved'],
                ['patient_id' => self::PATIENT_ID + 1, 'value' => '5.400', 'unit' => 'mmol/L', 'context' => 'fasting', 'measured_at' => '2026-11-20 10:00:00', 'timestamp_status' => 'resolved'],
            ]);

            $repository = new AnalyticsReadingRepository;
            $start = new DateTimeImmutable('2026-11-17T00:00:00Z');
            $end = new DateTimeImmutable('2026-11-24T00:00:00Z');
            $pressure = $repository->bloodPressure(self::PATIENT_ID, $start, $end);
            $glucose = $repository->bloodGlucose(self::PATIENT_ID, $start, $end);

            $this->assertCount(1, $pressure);
            $this->assertSame(120, $pressure[0]->getAttribute('systolic'));
            $this->assertSame('resolved', $pressure[0]->getAttribute('timestamp_status'));
            $this->assertCount(1, $glucose);
            $this->assertSame('resolved', $glucose[0]->getAttribute('timestamp_status'));
        } finally {
            Schema::dropIfExists('blood_glucose_readings');
            Schema::dropIfExists('blood_pressure_readings');
        }
    }

    public function test_internal_omission_metadata_is_not_exposed_by_application_service(): void
    {
        $principal = $this->selfPrincipal();
        $repository = Mockery::mock(AnalyticsReadingRepository::class);
        $repository->shouldReceive('bloodPressure')->once()->andReturn([]);
        $repository->shouldReceive('bloodGlucose')->once()->andReturn([]);

        $this->fakeSuccess();
        $result = $this->service($this->authorizedManager($principal), $repository)
            ->analyze($principal, self::PATIENT_ID, ['period' => '7d', 'timezone' => 'UTC']);

        $this->assertSame(array_keys($this->validResponse()), array_keys($result));
        $this->assertArrayNotHasKey('request_build', $result);
        $this->assertArrayNotHasKey('unresolved_storage_counts', $result);
        $this->assertArrayNotHasKey('omissions', $result);
    }

    public function test_client_receives_expected_request(): void
    {
        $principal = $this->selfPrincipal();
        $this->fakeSuccess();
        $result = $this->service($this->authorizedManager($principal), $this->emptyRepository())
            ->analyze($principal, self::PATIENT_ID, ['period' => '7d', 'timezone' => 'UTC']);
        $sentRequestId = null;
        Http::assertSent(static function (Request $request) use (&$sentRequestId): bool {
            $sentRequestId = $request->data()['request_id'] ?? null;

            return $request->url() === 'http://python.test:8001/api/v1/analytics'
                && $request->data()['contract_version'] === '1'
                && is_string($sentRequestId)
                && $sentRequestId !== '';
        });
        $this->assertSame($sentRequestId, $result['request_id']);
    }

    public function test_safe_client_failures_propagate(): void
    {
        $principal = $this->selfPrincipal();
        Http::fake(['*' => Http::response(['detail' => 'internal secret'], 503)]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Analytics service request failed.');
        $this->service($this->authorizedManager($principal), $this->emptyRepository())
            ->analyze($principal, self::PATIENT_ID, ['period' => '7d', 'timezone' => 'UTC']);
    }

    public function test_processing_timeout_exception_propagates_unchanged(): void
    {
        $principal = $this->selfPrincipal();
        Http::fake(['*' => Http::response([
            'error' => ['code' => 'processing_timeout', 'message' => 'Sensitive upstream detail.'],
        ], 504)]);

        $this->expectException(AnalyticsProcessingTimeoutException::class);
        $this->expectExceptionMessage('Analytics service request failed.');
        $this->service($this->authorizedManager($principal), $this->emptyRepository())
            ->analyze($principal, self::PATIENT_ID, ['period' => '7d', 'timezone' => 'UTC']);
    }

    public function test_generic_client_failure_remains_wrapped_as_analytics_service_exception(): void
    {
        $principal = $this->selfPrincipal();
        Http::fake(['*' => Http::response(['error' => ['code' => 'other']], 503)]);

        $this->expectException(AnalyticsServiceException::class);
        $this->expectExceptionMessage('Analytics service request failed.');
        $this->service($this->authorizedManager($principal), $this->emptyRepository())
            ->analyze($principal, self::PATIENT_ID, ['period' => '7d', 'timezone' => 'UTC']);
    }

    public function test_invalid_period_and_timezone_values_are_rejected(): void
    {
        $principal = $this->selfPrincipal();
        $access = Mockery::mock(PatientDataAccessContract::class);
        $access->shouldNotReceive('allowsPatientSelfAccess');
        $access->shouldNotReceive('allowsCaregiverPermission');
        $manager = new HealthReadingManager($access, Mockery::mock(AuditRecorder::class));
        $service = $this->service($manager, Mockery::mock(AnalyticsReadingRepository::class));

        try {
            $service->analyze($principal, self::PATIENT_ID, ['period' => 'week', 'timezone' => 'UTC']);
            $this->fail('Expected unsupported period to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Invalid analytics period selection.', $exception->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        $service->analyze($principal, self::PATIENT_ID, ['period' => '7d', 'timezone' => '+03:00']);
    }

    private function service(HealthReadingManager $manager, AnalyticsReadingRepository $repository): AnalyticsApplicationService
    {
        return new AnalyticsApplicationService($manager, $repository, new AnalyticsRequestBuilder, new AnalyticsServiceClient);
    }

    private function fakeSuccess(): void
    {
        $response = $this->validResponse();
        Http::fake(static function (Request $request) use ($response) {
            $payload = $request->data();
            $analysis = $payload['analysis_period'];
            $response['request_id'] = $payload['request_id'];
            $response['analysis'] = [
                'period' => $analysis['period'],
                'timezone' => $analysis['timezone'],
                'as_of' => $payload['as_of'],
                'current_window' => $analysis['current_window'],
                'comparison_window' => $analysis['comparison_window'],
            ];

            return Http::response($response, 200);
        });
    }

    private function selfPrincipal(): Authenticatable
    {
        return Mockery::mock(Authenticatable::class);
    }

    private function authorizedManager(Authenticatable $principal): HealthReadingManager
    {
        $access = Mockery::mock(PatientDataAccessContract::class);
        $access->shouldReceive('allowsPatientSelfAccess')->once()->with($principal, self::PATIENT_ID)->andReturnTrue();

        return new HealthReadingManager($access, Mockery::mock(AuditRecorder::class));
    }

    private function emptyRepository(): AnalyticsReadingRepository
    {
        $repository = Mockery::mock(AnalyticsReadingRepository::class);
        $repository->shouldReceive('bloodPressure')->andReturn([]);
        $repository->shouldReceive('bloodGlucose')->andReturn([]);

        return $repository;
    }

    private function readingSet(array $readings = []): array
    {
        return $readings;
    }

    private function pressure(string $measuredAt, ?int $pulse = 70, string $timestampStatus = 'resolved'): BloodPressureReading
    {
        $reading = new BloodPressureReading;
        $reading->setRawAttributes([
            'id' => 123, 'patient_id' => self::PATIENT_ID, 'recorded_by' => 456,
            'systolic' => 120, 'diastolic' => 80, 'pulse' => $pulse, 'unit' => 'mmHg',
            'measured_at' => $measuredAt, 'timestamp_status' => $timestampStatus,
            'notes' => 'private note', 'correction_history' => ['secret'],
        ], true);

        return $reading;
    }

    private function glucose(string $measuredAt, string $value, string $unit, string $context, string $timestampStatus = 'resolved'): BloodGlucoseReading
    {
        $reading = new BloodGlucoseReading;
        $reading->setRawAttributes([
            'id' => 789, 'patient_id' => self::PATIENT_ID, 'recorded_by' => 456,
            'value' => $value, 'unit' => $unit, 'context' => $context,
            'measured_at' => $measuredAt, 'timestamp_status' => $timestampStatus,
            'notes' => 'private note', 'correction_history' => ['secret'],
        ], true);

        return $reading;
    }

    private function validResponse(): array
    {
        $integer = ['reading_count' => 0, 'mean' => null, 'minimum' => null, 'maximum' => null];
        $glucose = ['reading_count' => 0, 'mean' => null, 'minimum' => null, 'maximum' => null];
        $trend = ['status' => 'not_requested', 'delta' => null, 'percent_delta' => null, 'direction' => null];
        $coverage = ['fully_missing_days' => [], 'partial_coverage_days' => []];
        $windowCounts = ['blood_pressure' => 0, 'blood_glucose' => 0];
        $excluded = ['after_as_of' => 0, 'outside_window' => 0];
        $perType = ['blood_pressure' => $excluded, 'blood_glucose' => $excluded];
        $perWindow = ['current' => $windowCounts, 'comparison' => $windowCounts];
        $windowTypeCoverage = ['blood_pressure' => $coverage, 'blood_glucose' => $coverage];

        return [
            'contract_version' => '1', 'algorithm_version' => '1.0.0',
            'request_id' => 'b645fbe5-093d-4aab-ae4b-d680035f12ac', 'status' => 'insufficient_data',
            'analysis' => [
                'period' => '7d', 'timezone' => 'UTC', 'as_of' => self::AS_OF,
                'current_window' => ['start_utc' => '2026-11-17T00:00:00Z', 'end_utc' => self::AS_OF],
                'comparison_window' => null,
            ],
            'summary' => ['blood_pressure' => 'insufficient_data', 'blood_glucose' => 'insufficient_data'],
            'metrics' => [
                'blood_pressure' => ['reading_count' => 0, 'unit' => 'mmHg', 'systolic' => $integer, 'diastolic' => $integer, 'pulse' => $integer],
                'blood_glucose' => ['reading_count' => 0, 'unit' => 'mmol/L', 'mean' => null, 'minimum' => null, 'maximum' => null, 'by_context' => ['fasting' => $glucose, 'after_meal' => $glucose, 'random' => $glucose, 'unspecified' => $glucose]],
            ],
            'time_series' => ['blood_pressure' => [], 'blood_glucose' => []],
            'trends' => ['systolic' => $trend, 'diastolic' => $trend, 'pulse' => $trend, 'blood_glucose' => $trend],
            'data_quality' => [
                'received' => ['current' => $windowCounts, 'comparison' => $windowCounts],
                'included' => ['current' => $windowCounts, 'comparison' => $windowCounts],
                'excluded' => ['current' => $perType, 'comparison' => $perType],
                'duplicate_timestamp_groups' => ['current' => $windowCounts, 'comparison' => $windowCounts],
                'duplicate_excess_readings' => ['current' => $windowCounts, 'comparison' => $windowCounts],
                'null_pulse_count' => ['current' => 0, 'comparison' => 0],
                'incomplete_current_day' => null,
                'day_coverage' => ['current' => $windowTypeCoverage, 'comparison' => $windowTypeCoverage],
                'warnings' => [],
            ],
            'limitations' => ['This response summarizes supplied measurements and does not diagnose or recommend treatment.'],
        ];
    }
}
