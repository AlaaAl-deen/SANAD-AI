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
        $pressure = $manager->recordPressure($user, $patient, [
            'systolic' => 128, 'diastolic' => 82,
            'measured_at' => '2026-01-15T09:30:00+03:00', 'measured_at_timezone' => 'Asia/Riyadh',
            'timestamp_status' => 'unresolved', 'recorded_by' => 999, 'patient_id' => 999,
        ]);
        $glucose = $manager->recordGlucose($user, $patient, [
            'value' => '5.275', 'unit' => 'mmol/L',
            'measured_at' => '2026-01-15T09:30:00Z', 'measured_at_timezone' => 'UTC',
            'timestamp_status' => 'resolved',
        ]);

        $this->assertSame($patient, $pressure->patient_id);
        $this->assertSame($user->id, $pressure->recorded_by);
        $this->assertSame('mmHg', $pressure->unit);
        $this->assertSame('2026-01-15 06:30:00', $pressure->getRawOriginal('measured_at'));
        $this->assertSame('Asia/Riyadh', $pressure->measured_at_timezone);
        $this->assertSame('resolved', $pressure->timestamp_status);
        $this->assertSame('5.275', $glucose->value);
        $this->assertSame('unspecified', $glucose->context);
        $this->assertSame('2026-01-15 09:30:00', $glucose->getRawOriginal('measured_at'));
        $this->assertSame('UTC', $glucose->measured_at_timezone);
        $this->assertSame('resolved', $glucose->timestamp_status);
    }

    public function test_correction_preserves_actor_patient_and_appends_immutable_history(): void
    {
        [$user, $manager] = $this->setupManager(true);
        $reading = BloodPressureReading::query()->forceCreate([
            'patient_id' => $this->patient(), 'systolic' => 120, 'diastolic' => 80, 'unit' => 'mmHg',
            'measured_at' => '2026-01-15 06:30:00', 'measured_at_timezone' => 'Asia/Riyadh',
            'timestamp_status' => 'resolved', 'recorded_by' => $user->id,
        ]);
        $manager->correct($user, 'blood_pressure', $reading->id, ['systolic' => 122, 'reason' => 'transcription']);
        $manager->correct($user, 'blood_pressure', $reading->id, ['diastolic' => 81]);

        $this->assertSame(122, $reading->fresh()->systolic);
        $this->assertSame(81, $reading->fresh()->diastolic);
        $this->assertSame('2026-01-15 06:30:00', $reading->fresh()->getRawOriginal('measured_at'));
        $this->assertSame('Asia/Riyadh', $reading->fresh()->measured_at_timezone);
        $this->assertSame('resolved', $reading->fresh()->timestamp_status);
        $this->assertSame(2, HealthReadingCorrection::query()->count());
        $firstCorrection = HealthReadingCorrection::query()->first();
        $this->assertSame(120, $firstCorrection->previous_values['systolic']);
        $this->assertArrayNotHasKey('measured_at_timezone', $firstCorrection->previous_values);
        $this->assertArrayNotHasKey('timestamp_status', $firstCorrection->corrected_values);
        $this->assertSame($user->id, HealthReadingCorrection::query()->first()->corrected_by);
        $this->expectException(\LogicException::class);
        HealthReadingCorrection::query()->first()->delete();
    }

    public function test_value_only_glucose_correction_preserves_unresolved_timestamp_metadata(): void
    {
        [$user, $manager] = $this->setupManager(true);
        $reading = BloodGlucoseReading::query()->forceCreate([
            'patient_id' => $this->patient(), 'value' => '5.275', 'unit' => 'mmol/L', 'context' => 'unspecified',
            'measured_at' => '2020-04-05 12:15:00', 'measured_at_timezone' => null,
            'timestamp_status' => 'unresolved', 'recorded_by' => $user->id,
        ]);

        $manager->correct($user, 'blood_glucose', $reading->id, ['value' => '5.500']);
        $fresh = $reading->fresh();
        $correction = HealthReadingCorrection::query()->firstOrFail();

        $this->assertSame('5.500', $fresh->value);
        $this->assertSame('2020-04-05 12:15:00', $fresh->getRawOriginal('measured_at'));
        $this->assertNull($fresh->measured_at_timezone);
        $this->assertSame('unresolved', $fresh->timestamp_status);
        $this->assertArrayNotHasKey('measured_at_timezone', $correction->previous_values);
        $this->assertArrayNotHasKey('timestamp_status', $correction->corrected_values);
    }

    public function test_resolved_timestamp_corrections_normalize_and_snapshot_metadata_for_both_reading_types(): void
    {
        [$user, $manager] = $this->setupManager(true);
        $patient = $this->patient();
        $pressure = BloodPressureReading::query()->forceCreate([
            'patient_id' => $patient, 'systolic' => 120, 'diastolic' => 80, 'unit' => 'mmHg',
            'measured_at' => '2026-01-15 06:30:00', 'measured_at_timezone' => 'UTC',
            'timestamp_status' => 'resolved', 'recorded_by' => $user->id,
        ]);
        $glucose = BloodGlucoseReading::query()->forceCreate([
            'patient_id' => $patient, 'value' => '5.275', 'unit' => 'mmol/L', 'context' => 'unspecified',
            'measured_at' => '2026-01-15 06:30:00', 'measured_at_timezone' => 'UTC',
            'timestamp_status' => 'resolved', 'recorded_by' => $user->id,
        ]);

        $manager->correct($user, 'blood_pressure', $pressure->id, [
            'measured_at' => '2026-01-16T09:30:00+03:00', 'measured_at_timezone' => 'Asia/Riyadh',
        ]);
        $manager->correct($user, 'blood_glucose', $glucose->id, [
            'measured_at' => '2026-01-17T09:30:00+03:00', 'measured_at_timezone' => 'Asia/Riyadh',
        ]);

        $this->assertCorrectedTimestampSnapshot('blood_pressure', $pressure->id, '2026-01-15 06:30:00', '2026-01-16 06:30:00');
        $this->assertCorrectedTimestampSnapshot('blood_glucose', $glucose->id, '2026-01-15 06:30:00', '2026-01-17 06:30:00');
    }

    public function test_timestamp_correction_rejects_invalid_pairs_spoofed_status_and_unresolved_records(): void
    {
        [$user] = $this->setupManager(true);
        $this->completeActorProfile($user);
        $patient = $this->patient();
        $this->actingAs($user, 'sanctum');
        $pressure = BloodPressureReading::query()->forceCreate([
            'patient_id' => $patient, 'systolic' => 120, 'diastolic' => 80, 'unit' => 'mmHg',
            'measured_at' => '2026-01-15 06:30:00', 'measured_at_timezone' => 'Asia/Riyadh',
            'timestamp_status' => 'resolved', 'recorded_by' => $user->id,
        ]);
        $glucose = BloodGlucoseReading::query()->forceCreate([
            'patient_id' => $patient, 'value' => '5.275', 'unit' => 'mmol/L', 'context' => 'unspecified',
            'measured_at' => '2026-01-15 06:30:00', 'measured_at_timezone' => 'Asia/Riyadh',
            'timestamp_status' => 'resolved', 'recorded_by' => $user->id,
        ]);

        foreach ([['blood-pressure', $pressure->id], ['blood-glucose', $glucose->id]] as [$type, $id]) {
            $url = "/api/v1/patient-profiles/{$patient}/health-data/{$type}/{$id}";
            $this->putJson($url, ['measured_at' => '2026-01-16T09:30:00+03:00'])
                ->assertUnprocessable()->assertJsonValidationErrors(['measured_at_timezone']);
            $this->putJson($url, ['measured_at_timezone' => 'Asia/Riyadh'])
                ->assertUnprocessable()->assertJsonValidationErrors(['measured_at']);
            $this->putJson($url, ['measured_at' => null, 'measured_at_timezone' => 'Asia/Riyadh'])
                ->assertUnprocessable()->assertJsonValidationErrors(['measured_at']);
            $this->putJson($url, ['measured_at' => '', 'measured_at_timezone' => ''])
                ->assertUnprocessable()->assertJsonValidationErrors(['measured_at', 'measured_at_timezone']);
            $this->putJson($url, ['measured_at' => '2026-01-16T09:30:00+04:00', 'measured_at_timezone' => 'Asia/Riyadh'])
                ->assertUnprocessable()->assertJsonValidationErrors(['measured_at', 'measured_at_timezone']);
            $this->putJson($url, ['timestamp_status' => 'resolved'])
                ->assertUnprocessable()->assertJsonValidationErrors(['timestamp_status']);
            $this->putJson($url, ['edit_timestamp' => '0'])
                ->assertUnprocessable()->assertJsonValidationErrors(['edit_timestamp']);
        }

        $this->putJson("/api/v1/patient-profiles/{$patient}/health-data/blood-pressure/{$pressure->id}", [
            'edit_timestamp' => '1',
            'measured_at' => '2026-01-16T09:30:00+03:00', 'measured_at_timezone' => 'Asia/Riyadh',
        ])->assertOk();
        $this->putJson("/api/v1/patient-profiles/{$patient}/health-data/blood-glucose/{$glucose->id}", [
            'edit_timestamp' => '1',
            'measured_at' => '2026-01-17T09:30:00+03:00', 'measured_at_timezone' => 'Asia/Riyadh',
        ])->assertOk();
        $otherPatient = $this->patient();
        $this->putJson("/api/v1/patient-profiles/{$otherPatient}/health-data/blood-pressure/{$pressure->id}", [
            'systolic' => 121,
        ])->assertNotFound();
        $this->assertDatabaseHas('blood_pressure_readings', [
            'id' => $pressure->id, 'measured_at' => '2026-01-16 06:30:00',
            'measured_at_timezone' => 'Asia/Riyadh', 'timestamp_status' => 'resolved',
        ]);
        $this->assertDatabaseHas('blood_glucose_readings', [
            'id' => $glucose->id, 'measured_at' => '2026-01-17 06:30:00',
            'measured_at_timezone' => 'Asia/Riyadh', 'timestamp_status' => 'resolved',
        ]);
        $this->putJson("/api/v1/patient-profiles/{$patient}/health-data/blood-pressure/{$pressure->id}", [
            'systolic' => 126,
        ])->assertOk();
        $this->assertDatabaseHas('blood_pressure_readings', [
            'id' => $pressure->id, 'systolic' => 126, 'measured_at' => '2026-01-16 06:30:00',
            'measured_at_timezone' => 'Asia/Riyadh', 'timestamp_status' => 'resolved',
        ]);
        foreach ([['blood_pressure', $pressure->id], ['blood_glucose', $glucose->id]] as [$type, $id]) {
            $class = $type === 'blood_pressure' ? BloodPressureReading::class : BloodGlucoseReading::class;
            $correctedReading = $class::query()->findOrFail($id);
            $correction = HealthReadingCorrection::query()->where('reading_type', $type)->where('reading_id', $id)->firstOrFail();
            $this->assertArrayNotHasKey('edit_timestamp', $correctedReading->getAttributes());
            $this->assertArrayNotHasKey('edit_timestamp', $correction->previous_values);
            $this->assertArrayNotHasKey('edit_timestamp', $correction->corrected_values);
        }

        $unresolvedPressure = BloodPressureReading::query()->forceCreate([
            'patient_id' => $patient, 'systolic' => 121, 'diastolic' => 81, 'unit' => 'mmHg',
            'measured_at' => '2019-06-01 12:00:00', 'measured_at_timezone' => null,
            'timestamp_status' => 'unresolved', 'recorded_by' => $user->id,
        ]);
        $unresolvedGlucose = BloodGlucoseReading::query()->forceCreate([
            'patient_id' => $patient, 'value' => '4.500', 'unit' => 'mmol/L', 'context' => 'unspecified',
            'measured_at' => '2019-06-01 12:00:00', 'measured_at_timezone' => null,
            'timestamp_status' => 'unresolved', 'recorded_by' => $user->id,
        ]);
        foreach ([['blood-pressure', $unresolvedPressure], ['blood-glucose', $unresolvedGlucose]] as [$type, $reading]) {
            $this->putJson("/api/v1/patient-profiles/{$patient}/health-data/{$type}/{$reading->id}", [
                'measured_at' => '2026-01-16T09:30:00+03:00', 'measured_at_timezone' => 'Asia/Riyadh',
            ])->assertUnprocessable()->assertJsonValidationErrors(['measured_at']);
            $this->assertSame('unresolved', $reading->fresh()->timestamp_status);
            $this->assertNull($reading->fresh()->measured_at_timezone);
        }

        $this->assertSame(3, HealthReadingCorrection::query()->count());
    }

    public function test_timestamp_edit_checkbox_is_retained_and_fieldset_reopened_after_validation_failure(): void
    {
        [$user] = $this->setupManager(true);
        $this->completeActorProfile($user);
        $patient = $this->patient();
        $reading = BloodPressureReading::query()->forceCreate([
            'patient_id' => $patient, 'systolic' => 120, 'diastolic' => 80, 'unit' => 'mmHg',
            'measured_at' => '2026-01-15 06:30:00', 'measured_at_timezone' => 'Asia/Riyadh',
            'timestamp_status' => 'resolved', 'recorded_by' => $user->id,
        ]);
        $showUrl = "/patients/{$patient}/health-data/blood-pressure/{$reading->id}";

        $this->actingAs($user)->from($showUrl)->put($showUrl, [
            'edit_timestamp' => '1',
            'measured_at' => '2026-01-16T09:30:00+04:00',
            'measured_at_timezone' => 'Asia/Riyadh',
        ])->assertRedirect($showUrl)->assertSessionHasInput('edit_timestamp', '1');

        $html = $this->get($showUrl)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<input type="checkbox" name="edit_timestamp" value="1"[^>]*checked/', $html);
        $this->assertSame(1, preg_match('/<fieldset[^>]*id="timestamp-edit-fields"[^>]*>/', $html, $fieldset));
        $this->assertStringNotContainsString('disabled', $fieldset[0]);
        $this->assertStringNotContainsString('hidden', $fieldset[0]);
    }

    public function test_unauthorized_timestamp_correction_does_not_change_the_reading(): void
    {
        [$user, $manager] = $this->setupManager(false);
        $reading = BloodPressureReading::query()->forceCreate([
            'patient_id' => $this->patient(), 'systolic' => 120, 'diastolic' => 80, 'unit' => 'mmHg',
            'measured_at' => '2026-01-15 06:30:00', 'measured_at_timezone' => 'Asia/Riyadh',
            'timestamp_status' => 'resolved', 'recorded_by' => $user->id,
        ]);

        try {
            $manager->correct($user, 'blood_pressure', $reading->id, [
                'measured_at' => '2026-01-16T09:30:00+03:00', 'measured_at_timezone' => 'Asia/Riyadh',
            ]);
            $this->fail('Unauthorized correction should be rejected.');
        } catch (AuthorizationException) {
            // Expected: the manager authorizes before opening the correction transaction.
        }

        $this->assertSame('2026-01-15 06:30:00', $reading->fresh()->getRawOriginal('measured_at'));
        $this->assertSame('Asia/Riyadh', $reading->fresh()->measured_at_timezone);
        $this->assertSame('resolved', $reading->fresh()->timestamp_status);
        $this->assertSame(0, HealthReadingCorrection::query()->count());
    }

    public function test_unauthorized_access_fails_closed_without_writing(): void
    {
        [$user, $manager] = $this->setupManager(false);
        $this->expectException(AuthorizationException::class);
        $manager->recordGlucose($user, $this->patient(), [
            'value' => '5.275', 'unit' => 'mmol/L',
            'measured_at' => '2026-01-15T09:30:00Z', 'measured_at_timezone' => 'UTC',
        ]);
    }

    public function test_api_requires_authentication_and_validates_glucose_units(): void
    {
        $patient = $this->patient();
        $this->getJson("/api/v1/patient-profiles/{$patient}/health-data")->assertUnauthorized();

        [$user] = $this->setupManager(true);
        $this->completeActorProfile($user);
        $this->actingAs($user, 'sanctum')->postJson("/api/v1/patient-profiles/{$patient}/health-data/blood-glucose", [
            'value' => '5.275', 'unit' => 'invalid',
            'measured_at' => '2026-01-15T09:30:00Z', 'measured_at_timezone' => 'UTC',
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
            'systolic' => 125, 'diastolic' => 79,
            'measured_at' => '2026-01-15T09:30:00+03:00', 'measured_at_timezone' => 'Asia/Riyadh',
            'timestamp_status' => 'resolved',
            'patient_id' => $otherPatient, 'recorded_by' => 99999,
        ])->assertCreated()->assertJsonPath('data.patient_id', $patient)->assertJsonPath('data.recorded_by', $user->id);

        $readingId = $created->json('data.id');
        $this->assertDatabaseHas('blood_pressure_readings', [
            'id' => $readingId,
            'measured_at' => '2026-01-15 06:30:00',
            'measured_at_timezone' => 'Asia/Riyadh',
            'timestamp_status' => 'resolved',
        ]);

        $glucose = $this->postJson("/api/v1/patient-profiles/{$patient}/health-data/blood-glucose", [
            'value' => '5.275', 'unit' => 'mmol/L',
            'measured_at' => '2026-01-15T09:30:00Z', 'measured_at_timezone' => 'UTC',
            'timestamp_status' => 'resolved',
        ])->assertCreated();
        $this->assertDatabaseHas('blood_glucose_readings', [
            'id' => $glucose->json('data.id'),
            'measured_at' => '2026-01-15 09:30:00',
            'measured_at_timezone' => 'UTC',
            'timestamp_status' => 'resolved',
        ]);

        $this->getJson("/api/v1/patient-profiles/{$otherPatient}/health-data/blood-pressure/{$readingId}")->assertNotFound();
        $this->assertDatabaseHas('blood_pressure_readings', ['id' => $readingId, 'patient_id' => $patient, 'recorded_by' => $user->id]);
    }

    public function test_api_rejects_missing_or_inconsistent_measurement_timezone_data(): void
    {
        [$user] = $this->setupManager(true);
        $this->completeActorProfile($user);
        $patient = $this->patient();
        $this->actingAs($user, 'sanctum');

        $cases = [
            [
                ['measured_at' => '2026-01-15T09:30:00', 'measured_at_timezone' => 'Asia/Riyadh'],
                ['measured_at', 'measured_at_timezone'],
            ],
            [
                ['measured_at' => '2026-01-15T09:30:00+03:00'],
                ['measured_at_timezone'],
            ],
            [
                ['measured_at' => '2026-01-15T09:30:00+03:00', 'measured_at_timezone' => 'Invalid/Zone'],
                ['measured_at', 'measured_at_timezone'],
            ],
            [
                ['measured_at' => '2026-01-15T09:30:00+04:00', 'measured_at_timezone' => 'Asia/Riyadh'],
                ['measured_at', 'measured_at_timezone'],
            ],
        ];

        foreach ($cases as [$timestampFields, $errorFields]) {
            $this->postJson("/api/v1/patient-profiles/{$patient}/health-data/blood-pressure", [
                'systolic' => 125,
                'diastolic' => 79,
                ...$timestampFields,
            ])->assertUnprocessable()->assertJsonValidationErrors($errorFields);
        }

        $this->assertSame(0, BloodPressureReading::query()->count());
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

    private function assertCorrectedTimestampSnapshot(string $type, int $id, string $oldAt, string $newAt): void
    {
        $class = $type === 'blood_pressure' ? BloodPressureReading::class : BloodGlucoseReading::class;
        $reading = $class::query()->findOrFail($id);
        $correction = HealthReadingCorrection::query()
            ->where('reading_type', $type)
            ->where('reading_id', $id)
            ->firstOrFail();

        $this->assertSame($newAt, $reading->getRawOriginal('measured_at'));
        $this->assertSame('Asia/Riyadh', $reading->measured_at_timezone);
        $this->assertSame('resolved', $reading->timestamp_status);
        $this->assertSame($oldAt, $correction->previous_values['measured_at']);
        $this->assertSame('UTC', $correction->previous_values['measured_at_timezone']);
        $this->assertSame('resolved', $correction->previous_values['timestamp_status']);
        $this->assertSame($newAt, $correction->corrected_values['measured_at']);
        $this->assertSame('Asia/Riyadh', $correction->corrected_values['measured_at_timezone']);
        $this->assertSame('resolved', $correction->corrected_values['timestamp_status']);
    }
}
