<?php

namespace Tests\Feature\MedicationManagement;

use App\Models\User;
use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\CareNetwork\Domain\CareRelationshipStatus;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\CareNetwork\Models\CareRelationship;
use App\Modules\CareNetwork\Models\CareRelationshipPermission;
use App\Modules\MedicationManagement\Application\MedicationManager;
use App\Modules\MedicationManagement\Application\MedicationScheduleRules;
use App\Modules\MedicationManagement\Contracts\MedicationScheduleReadContract;
use App\Modules\MedicationManagement\Models\MedicationChangeHistory;
use App\Modules\MedicationManagement\Models\PatientMedication;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

final class MedicationManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_patient_is_read_only_and_authorized_caregiver_can_manage_preserving_history(): void
    {
        [$owner, $patient] = $this->patient();
        [$caregiver] = $this->caregiver();
        $this->grantMedicationPermission($patient, $caregiver);
        $this->actingAs($owner, 'sanctum');
        $this->getJson($this->url($patient))->assertOk()->assertJsonCount(0, 'data');
        $this->postJson($this->url($patient), $this->payload())->assertForbidden();
        $this->actingAs($caregiver, 'sanctum');
        $outsideWindow = $this->payload();
        $outsideWindow['start_date'] = '2026-11-18';
        $outsideWindow['end_date'] = '2026-11-18';
        $this->postJson($this->url($patient), $outsideWindow)->assertUnprocessable();

        $response = $this->postJson($this->url($patient), $this->payload());
        $response->assertCreated()->assertJsonPath('data.patient_id', $patient)->assertJsonPath('data.created_by', $caregiver->id);
        $medicationId = (int) $response->json('data.id');
        $this->assertDatabaseHas('patient_medications', ['id' => $medicationId, 'patient_id' => $patient, 'created_by' => $caregiver->id]);
        $this->assertDatabaseHas('medication_schedules', ['patient_medication_id' => $medicationId, 'timezone' => 'Asia/Riyadh']);

        $this->getJson($this->url($patient))->assertOk()->assertJsonPath('data.0.id', $medicationId);
        $this->getJson($this->url($patient).'/'.$medicationId)->assertOk()->assertJsonPath('data.medication_name', 'Example medication');
        $this->putJson($this->url($patient).'/'.$medicationId, ['end_date' => '2026-11-18'])->assertUnprocessable();
        $this->putJson($this->url($patient).'/'.$medicationId, ['start_date' => '2026-11-19'])->assertUnprocessable();

        $this->putJson($this->url($patient).'/'.$medicationId, [
            'medication_name' => 'Corrected medication', 'patient_id' => 999999, 'created_by' => 999999,
        ])->assertOk()->assertJsonPath('data.patient_id', $patient)->assertJsonPath('data.created_by', $caregiver->id);
        $this->putJson($this->url($patient).'/'.$medicationId.'/schedule', [
            'frequency_type' => 'twice_daily', 'frequency_interval' => null, 'scheduled_times' => ['08:00', '20:00'],
            'scheduled_days' => [], 'timezone' => 'Asia/Riyadh', 'effective_start_date' => '2026-11-19', 'effective_end_date' => null,
        ])->assertOk()->assertJsonPath('data.schedule.frequency_type', 'twice_daily');
        $this->putJson($this->url($patient).'/'.$medicationId, ['instructions' => 'Changed instructions'])->assertOk();

        $record = PatientMedication::query()->findOrFail($medicationId);
        $this->assertSame($patient, (int) $record->patient_id);
        $this->assertSame((int) $caregiver->id, (int) $record->created_by);
        $history = MedicationChangeHistory::query()->where('patient_medication_id', $medicationId)->orderBy('id')->get();
        $this->assertCount(4, $history);
        $this->assertSame('Example medication', $history[1]->previous_values['medication_name']);
        $this->assertSame('Corrected medication', $history[1]->new_values['medication_name']);
        $this->assertSame('once_daily', $history[2]->previous_values['frequency_type']);
        $this->assertSame('twice_daily', $history[2]->new_values['frequency_type']);
        $this->assertSame('Changed instructions', $history[3]->new_values['instructions']);
        $this->assertSame((int) $caregiver->id, (int) $history[3]->actor_user_id);
        try {
            $history[0]->update(['reason' => 'tampered']);
            $this->fail('Historical medication change was editable.');
        } catch (\LogicException) {
            $this->assertTrue(true);
        }
        $this->expectException(\LogicException::class);
        $history[0]->delete();
    }

    public function test_schedule_frequency_validation_lifecycle_and_sensitive_audit_metadata(): void
    {
        [$owner, $patient] = $this->patient();
        [$caregiver] = $this->caregiver();
        $this->grantMedicationPermission($patient, $caregiver);
        $this->actingAs($caregiver, 'sanctum');
        $bad = $this->payload();
        $bad['schedule']['frequency_type'] = 'twice_daily';
        $this->postJson($this->url($patient), $bad)->assertUnprocessable();
        $badDose = $this->payload();
        $badDose['dosage_value'] = '0';
        $this->postJson($this->url($patient), $badDose)->assertUnprocessable();
        $badRoute = $this->payload();
        $badRoute['route'] = 'inferred';
        $this->postJson($this->url($patient), $badRoute)->assertUnprocessable();
        $badSource = $this->payload();
        $badSource['prescription_source'] = 'unverified';
        $this->postJson($this->url($patient), $badSource)->assertUnprocessable();

        $created = $this->postJson($this->url($patient), $this->payload())->assertCreated()->json('data');
        $id = (int) $created['id'];
        $this->postJson($this->url($patient).'/'.$id.'/hold', ['reason' => 'temporary'])->assertOk()->assertJsonPath('data.status', 'ON_HOLD');
        $this->postJson($this->url($patient).'/'.$id.'/resume', ['reason' => 'reviewed'])->assertOk()->assertJsonPath('data.status', 'ACTIVE');
        $this->postJson($this->url($patient).'/'.$id.'/complete', ['reason' => 'course ended'])->assertOk()->assertJsonPath('data.status', 'COMPLETED');
        $this->postJson($this->url($patient).'/'.$id.'/resume', ['reason' => 'not permitted'])->assertUnprocessable();
        $this->putJson($this->url($patient).'/'.$id, ['instructions' => 'should not be editable'])->assertUnprocessable();

        $metadata = DB::table('audit_logs')->where('subject_type', 'patient_medication')->orderByDesc('id')->value('metadata');
        $metadata = json_decode((string) $metadata, true);
        $this->assertSame(['profile_id' => $patient, 'component' => 'medication_management', 'status_from' => 'ACTIVE', 'status_to' => 'COMPLETED'], $metadata);
        $encoded = json_encode($metadata);
        foreach (['Example medication', '5.0000', 'Take with food', 'course ended'] as $privateValue) {
            $this->assertStringNotContainsString($privateValue, (string) $encoded);
        }
    }

    public function test_all_supported_schedule_types_and_invalid_schedule_values_are_rejected(): void
    {
        $base = [
            'frequency_type' => '', 'frequency_interval' => null, 'scheduled_times' => ['08:00'], 'scheduled_days' => [],
            'timezone' => 'Asia/Riyadh', 'effective_start_date' => '2026-11-19', 'effective_end_date' => null,
        ];
        $cases = [
            ['once_daily', ['08:00'], null, []],
            ['twice_daily', ['08:00', '20:00'], null, []],
            ['three_times_daily', ['08:00', '14:00', '20:00'], null, []],
            ['four_times_daily', ['06:00', '12:00', '18:00', '22:00'], null, []],
            ['every_n_hours', ['08:00'], 8, []],
            ['selected_days', ['08:00'], null, ['mon', 'wed', 'fri']],
            ['custom_times', ['08:00', '12:30', '21:00'], null, []],
        ];
        foreach ($cases as [$frequency, $times, $interval, $days]) {
            $validated = MedicationScheduleRules::validate(array_replace($base, [
                'frequency_type' => $frequency, 'scheduled_times' => $times,
                'frequency_interval' => $interval, 'scheduled_days' => $days,
            ]));
            $this->assertSame($frequency, $validated['frequency_type']);
        }

        $invalidSchedules = [
            array_replace($base, ['frequency_type' => 'invalid']),
            array_replace($base, ['frequency_type' => 'once_daily', 'scheduled_times' => ['8:00']]),
            array_replace($base, ['frequency_type' => 'selected_days', 'scheduled_days' => ['funday']]),
            array_replace($base, ['frequency_type' => 'every_n_hours', 'frequency_interval' => 0]),
            array_replace($base, ['frequency_type' => 'once_daily', 'effective_end_date' => '2026-11-18']),
        ];
        foreach ($invalidSchedules as $invalid) {
            try {
                MedicationScheduleRules::validate($invalid);
                $this->fail('Invalid schedule was accepted.');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_audit_failure_does_not_undo_a_committed_medication(): void
    {
        [, $patient] = $this->patient();
        [$caregiver] = $this->caregiver();
        $this->grantMedicationPermission($patient, $caregiver);
        $this->actingAs($caregiver, 'sanctum');
        $recorder = Mockery::mock(AuditRecorder::class);
        $recorder->shouldReceive('record')->once()->andThrow(new \RuntimeException('audit unavailable'));
        $this->app->instance(AuditRecorder::class, $recorder);

        $record = app(MedicationManager::class)->create($caregiver, $patient, $this->medicationInput(), $this->payload()['schedule']);

        $this->assertDatabaseHas('patient_medications', ['id' => $record->id, 'patient_id' => $patient]);
        $this->assertDatabaseHas('medication_change_histories', ['patient_medication_id' => $record->id, 'change_type' => 'created']);
    }

    public function test_caregiver_requires_exact_permission_active_relationship_and_active_accounts(): void
    {
        [$owner, $patient] = $this->patient();
        [$caregiver] = $this->caregiver();
        $relationship = CareRelationship::query()->create([
            'patient_profile_id' => $patient, 'caregiver_user_id' => $caregiver->id,
            'status' => CareRelationshipStatus::Active->value, 'activated_at' => now(),
        ]);
        $this->actingAs($caregiver, 'sanctum');
        $this->getJson($this->url($patient))->assertForbidden();
        CareRelationshipPermission::query()->create([
            'care_relationship_id' => $relationship->id, 'permission_group' => PermissionGroup::MedicationsManage->value,
        ]);
        $this->getJson($this->url($patient))->assertOk();
        $caregiver->forceFill(['status' => 'inactive'])->save();
        $this->getJson($this->url($patient))->assertForbidden();
        $caregiver->forceFill(['status' => 'active'])->save();
        $relationship->forceFill(['status' => CareRelationshipStatus::Terminated->value, 'terminated_at' => now()])->save();
        $this->getJson($this->url($patient))->assertForbidden();
        $relationship->forceFill(['status' => CareRelationshipStatus::Active->value, 'terminated_at' => null])->save();
        $owner->forceFill(['status' => 'inactive'])->save();
        $this->getJson($this->url($patient))->assertForbidden();
    }

    public function test_authorized_representative_without_medication_permission_is_denied(): void
    {
        [$representative] = $this->caregiver();
        $profile = PersonalProfile::query()->create([
            'user_id' => null, 'full_name' => 'Represented Patient', 'date_of_birth' => '1940-01-01',
            'gender' => 'female', 'profile_completion_status' => 'complete',
        ]);
        $patient = PatientProfile::query()->create([
            'personal_profile_id' => $profile->id, 'patient_number' => 'RP'.Str::upper(Str::random(8)),
            'created_by_user_id' => $representative->id,
        ]);
        DB::table('authorized_representative_assignments')->insert([
            'patient_profile_id' => $patient->id, 'representative_user_id' => $representative->id,
            'assigned_by_user_id' => $representative->id, 'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $relationship = CareRelationship::query()->create([
            'patient_profile_id' => $patient->id, 'caregiver_user_id' => $representative->id,
            'status' => CareRelationshipStatus::Active->value, 'activated_at' => now(),
        ]);
        CareRelationshipPermission::query()->create([
            'care_relationship_id' => $relationship->id, 'permission_group' => PermissionGroup::HealthDataView->value,
        ]);
        $this->actingAs($representative, 'sanctum');
        $this->getJson($this->url((int) $patient->id))->assertForbidden();
    }

    public function test_patient_scope_and_schedule_read_contract_reject_idor_and_unauthorized_access(): void
    {
        [$owner, $patient] = $this->patient();
        [$otherOwner, $otherPatient] = $this->patient();
        [$caregiver] = $this->caregiver();
        $this->grantMedicationPermission($patient, $caregiver);
        $this->actingAs($caregiver, 'sanctum');
        $record = app(MedicationManager::class)->create($caregiver, $patient, $this->medicationInput(), $this->payload()['schedule']);
        $snapshots = app(MedicationScheduleReadContract::class)->activeSchedulesForPatient($caregiver, $patient);
        $this->assertCount(1, $snapshots);
        $this->assertSame($record->id, $snapshots[0]->medicationId);
        $this->assertSame('Asia/Riyadh', $snapshots[0]->timezone);
        $tomorrow = now('Asia/Riyadh')->addDay()->toDateString();
        $futureMedication = array_replace($this->medicationInput(), ['start_date' => $tomorrow]);
        $futureSchedule = array_replace($this->payload()['schedule'], ['effective_start_date' => $tomorrow]);
        app(MedicationManager::class)->create($caregiver, $patient, $futureMedication, $futureSchedule);
        $this->assertCount(1, app(MedicationScheduleReadContract::class)->activeSchedulesForPatient($caregiver, $patient));
        $this->getJson($this->url($otherPatient).'/'.$record->id)->assertForbidden();
        $this->actingAs($otherOwner, 'sanctum');
        $this->getJson($this->url($patient).'/'.$record->id)->assertForbidden();
        $this->assertSame(0, PatientMedication::query()->where('patient_id', $otherPatient)->count());
    }

    private function payload(): array
    {
        return $this->medicationInput() + ['schedule' => [
            'frequency_type' => 'once_daily', 'frequency_interval' => null,
            'scheduled_times' => ['08:00'], 'scheduled_days' => [], 'timezone' => 'Asia/Riyadh',
            'effective_start_date' => '2026-11-19', 'effective_end_date' => null,
        ]];
    }

    private function medicationInput(): array
    {
        return [
            'medication_name' => 'Example medication', 'strength' => '10 mg', 'dosage_value' => '5.0000',
            'dosage_unit' => 'mg', 'route' => 'oral', 'start_date' => '2026-11-19', 'end_date' => null,
            'prescription_source' => 'physician', 'prescription_source_details' => null,
            'instructions' => 'Take with food',
        ];
    }

    private function url(int $patient): string
    {
        return "/api/v1/patient-profiles/{$patient}/medications";
    }

    /** @return array{User, int} */
    private function patient(): array
    {
        $user = User::factory()->create();
        $profile = PersonalProfile::query()->create([
            'user_id' => $user->id, 'full_name' => 'Medication Patient', 'date_of_birth' => '1950-01-01',
            'gender' => 'female', 'profile_completion_status' => 'complete',
        ]);
        $patient = PatientProfile::query()->create([
            'personal_profile_id' => $profile->id, 'patient_number' => 'MM'.Str::upper(Str::random(8)), 'created_by_user_id' => $user->id,
        ]);

        return [$user, (int) $patient->id];
    }

    private function caregiver(): array
    {
        $user = User::factory()->create();
        $profile = PersonalProfile::query()->create([
            'user_id' => $user->id, 'full_name' => 'Medication Caregiver', 'date_of_birth' => '1980-01-01',
            'gender' => 'female', 'profile_completion_status' => 'incomplete',
        ]);
        app(InitialRoleSelectionContract::class)->replaceForProfile((int) $profile->id, ['caregiver']);
        DB::transaction(function () use ($profile): void {
            $locked = PersonalProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $locked->profile_completion_status = 'complete';
            $locked->role_selection_locked_at = now();
            $locked->save();
        });
        DB::table('caregiver_profiles')->insert(['personal_profile_id' => $profile->id, 'created_at' => now(), 'updated_at' => now()]);

        return [$user];
    }

    private function grantMedicationPermission(int $patient, User $caregiver): void
    {
        $relationship = CareRelationship::query()->create([
            'patient_profile_id' => $patient, 'caregiver_user_id' => $caregiver->id,
            'status' => CareRelationshipStatus::Active->value, 'activated_at' => now(),
        ]);
        CareRelationshipPermission::query()->create([
            'care_relationship_id' => $relationship->id,
            'permission_group' => PermissionGroup::MedicationsManage->value,
        ]);
    }
}
