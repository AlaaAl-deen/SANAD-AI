<?php

namespace Tests\Feature\HealthData;

use App\Models\User;
use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditEvent;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\HealthData\Application\HealthReadingManager;
use App\Modules\HealthData\Models\BloodGlucoseReading;
use App\Modules\HealthData\Models\BloodPressureReading;
use App\Modules\HealthData\Models\HealthReadingCorrection;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class HealthReadingManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_recording_assigns_patient_and_actor_on_the_server_and_keeps_decimal_precision(): void
    {
        [$user, $manager] = $this->setupManager(true);
        $patient = $this->patient();
        $pressure = $manager->recordPressure($user, $patient, ['systolic' => 128, 'diastolic' => 82, 'measured_at' => now(), 'recorded_by' => 999, 'patient_id' => 999]);
        $glucose = $manager->recordGlucose($user, $patient, ['value' => '5.275', 'unit' => 'mmol/L', 'measured_at' => now()]);

        $this->assertSame($patient, $pressure->patient_id);
        $this->assertSame($user->id, $pressure->recorded_by);
        $this->assertSame('mmHg', $pressure->unit);
        $this->assertSame('5.275', $glucose->value);
        $this->assertSame('unspecified', $glucose->context);
    }

    public function test_correction_preserves_actor_patient_and_appends_immutable_history(): void
    {
        [$user, $manager] = $this->setupManager(true);
        $reading = BloodPressureReading::query()->forceCreate(['patient_id' => $this->patient(), 'systolic' => 120, 'diastolic' => 80, 'unit' => 'mmHg', 'measured_at' => now(), 'recorded_by' => $user->id]);
        $manager->correct($user, 'blood_pressure', $reading->id, ['systolic' => 122, 'reason' => 'transcription']);
        $manager->correct($user, 'blood_pressure', $reading->id, ['diastolic' => 81]);

        $this->assertSame(122, $reading->fresh()->systolic);
        $this->assertSame(81, $reading->fresh()->diastolic);
        $this->assertSame(2, HealthReadingCorrection::query()->count());
        $this->assertSame(120, HealthReadingCorrection::query()->first()->previous_values['systolic']);
        $this->assertSame($user->id, HealthReadingCorrection::query()->first()->corrected_by);
        $this->expectException(\LogicException::class);
        HealthReadingCorrection::query()->first()->delete();
    }

    public function test_unauthorized_access_fails_closed_without_writing(): void
    {
        [$user, $manager] = $this->setupManager(false);
        $this->expectException(AuthorizationException::class);
        $manager->recordGlucose($user, $this->patient(), ['value' => '5.275', 'unit' => 'mmol/L', 'measured_at' => now()]);
    }

    public function test_api_requires_authentication_and_validates_glucose_units(): void
    {
        $patient = $this->patient();
        $this->getJson("/api/v1/patient-profiles/{$patient}/health-data")->assertUnauthorized();

        [$user] = $this->setupManager(true);
        $this->completeActorProfile($user);
        $this->actingAs($user, 'sanctum')->postJson("/api/v1/patient-profiles/{$patient}/health-data/blood-glucose", [
            'value' => '5.275', 'unit' => 'invalid', 'measured_at' => now()->toDateTimeString(),
        ])->assertUnprocessable()->assertJsonValidationErrors(['unit']);
        $this->assertSame(0, BloodGlucoseReading::query()->count());
    }

    public function test_api_assigns_actor_and_patient_and_blocks_cross_patient_idor(): void
    {
        [$user] = $this->setupManager(true);
        $this->completeActorProfile($user);
        $patient = $this->patient();
        $otherPatient = $this->patient();
        $this->actingAs($user, 'sanctum');
        $created = $this->postJson("/api/v1/patient-profiles/{$patient}/health-data/blood-pressure", [
            'systolic' => 125, 'diastolic' => 79, 'measured_at' => now()->toDateTimeString(),
            'patient_id' => $otherPatient, 'recorded_by' => 99999,
        ])->assertCreated()->assertJsonPath('data.patient_id', $patient)->assertJsonPath('data.recorded_by', $user->id);

        $readingId = $created->json('data.id');
        $this->getJson("/api/v1/patient-profiles/{$otherPatient}/health-data/blood-pressure/{$readingId}")->assertNotFound();
        $this->assertDatabaseHas('blood_pressure_readings', ['id' => $readingId, 'patient_id' => $patient, 'recorded_by' => $user->id]);
    }

    public function test_api_history_is_paginated(): void
    {
        [$user] = $this->setupManager(true);
        $this->completeActorProfile($user);
        $patient = $this->patient();
        foreach (range(1, 23) as $i) {
            BloodGlucoseReading::query()->forceCreate(['patient_id' => $patient, 'value' => '5.275', 'unit' => 'mmol/L', 'context' => 'unspecified', 'measured_at' => now()->subMinutes($i), 'recorded_by' => $user->id]);
        }
        $response = $this->actingAs($user, 'sanctum')->getJson("/api/v1/patient-profiles/{$patient}/health-data/blood-glucose")->assertOk();
        $this->assertCount(20, $response->json('data'));
        $this->assertSame(23, $response->json('total'));
    }

    private function setupManager(bool $allowed): array
    {
        $user = User::factory()->create();
        $access = Mockery::mock(PatientDataAccessContract::class);
        $access->shouldReceive('allowsPatientSelfAccess')->andReturn($allowed);
        $access->shouldReceive('allowsCaregiverPermission')->andReturn(false);
        $audit = Mockery::mock(AuditRecorder::class);
        $audit->shouldReceive('record')->zeroOrMoreTimes()->with(Mockery::type(AuditEvent::class));
        $manager = new HealthReadingManager($access, $audit);
        $this->app->instance(PatientDataAccessContract::class, $access);
        $this->app->instance(HealthReadingManager::class, $manager);

        return [$user, $manager];
    }

    private function patient(): int
    {
        return (int) DB::table('patient_profiles')->insertGetId([
            'personal_profile_id' => DB::table('personal_profiles')->insertGetId([
                'user_id' => User::factory()->create()->id, 'full_name' => 'Test Patient', 'date_of_birth' => '1950-01-01', 'gender' => 'female', 'profile_completion_status' => 'complete', 'created_at' => now(), 'updated_at' => now(),
            ]), 'patient_number' => 'T'.uniqid(), 'created_by_user_id' => User::factory()->create()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function completeActorProfile(User $user): void
    {
        PersonalProfile::query()->create([
            'user_id' => $user->id,
            'full_name' => 'API test actor',
            'date_of_birth' => '1990-01-01',
            'gender' => 'female',
            'profile_completion_status' => 'complete',
        ]);
    }
}
