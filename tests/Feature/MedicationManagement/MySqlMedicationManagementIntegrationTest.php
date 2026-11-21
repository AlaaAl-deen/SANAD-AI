<?php

namespace Tests\Feature\MedicationManagement;

use App\Models\User;
use App\Modules\CareNetwork\Domain\CareRelationshipStatus;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\CareNetwork\Models\CareRelationship;
use App\Modules\CareNetwork\Models\CareRelationshipPermission;
use App\Modules\MedicationManagement\Models\MedicationChangeHistory;
use App\Modules\MedicationManagement\Models\PatientMedication;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\MySqlIntegrationTestCase;

final class MySqlMedicationManagementIntegrationTest extends MySqlIntegrationTestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        // The base createApplication guard runs before this test case can migrate.
        parent::setUp();
        $this->assertSame('sanad_ai_test', DB::connection()->getDatabaseName());
        $this->assertSame('mysql', DB::connection()->getDriverName());
    }

    public function test_mysql_medication_create_history_correction_and_patient_scope(): void
    {
        [$owner, $patient] = $this->patient();
        [, $otherPatient] = $this->patient();
        [$caregiver] = $this->caregiver();
        $this->grantMedicationPermission($patient, $caregiver);
        $this->actingAs($owner, 'sanctum');
        $this->getJson($this->url($patient))->assertOk()->assertJsonPath('meta.total', 0);
        $this->postJson($this->url($patient), $this->payload())->assertForbidden();
        $this->actingAs($caregiver, 'sanctum');

        $created = $this->postJson($this->url($patient), $this->payload())->assertCreated()->json('data');
        $id = (int) $created['id'];
        $this->assertSame($patient, (int) $created['patient_id']);
        $this->assertSame((int) $caregiver->id, (int) $created['created_by']);
        $this->assertSame('Asia/Riyadh', $created['schedule']['timezone']);
        $this->assertTrue(Schema::hasTable('medication_change_histories'));

        $this->putJson($this->url($patient).'/'.$id, [
            'medication_name' => 'Adjusted medicine', 'patient_id' => $otherPatient, 'created_by' => 999999,
        ])->assertOk()->assertJsonPath('data.patient_id', $patient)->assertJsonPath('data.created_by', $caregiver->id);
        $this->putJson($this->url($patient).'/'.$id, ['instructions' => 'Adjusted instructions'])->assertOk();

        $this->getJson($this->url($patient).'/'.$id.'/history')->assertOk()->assertJsonPath('data.1.new_values.medication_name', 'Adjusted medicine');
        $this->assertSame(3, MedicationChangeHistory::query()->where('patient_medication_id', $id)->count());
        $history = MedicationChangeHistory::query()->where('patient_medication_id', $id)->orderBy('id')->get();
        $this->assertSame('Example medication', $history[1]->previous_values['medication_name']);
        $this->assertSame('Adjusted medicine', $history[1]->new_values['medication_name']);
        $this->assertSame((int) $caregiver->id, (int) $history[1]->actor_user_id);
        $this->assertSame($patient, (int) PatientMedication::query()->findOrFail($id)->patient_id);

        $this->getJson($this->url($otherPatient).'/'.$id)->assertForbidden();
        $this->assertSame(1, PatientMedication::query()->where('patient_id', $patient)->count());
        $this->assertSame(0, PatientMedication::query()->where('patient_id', $otherPatient)->count());
    }

    public function test_concurrent_mysql_updates_preserve_a_serial_history_chain(): void
    {
        [, $patient] = $this->patient();
        [$caregiver] = $this->caregiver();
        $this->grantMedicationPermission($patient, $caregiver);
        $this->actingAs($caregiver, 'sanctum');
        $created = $this->postJson($this->url($patient), $this->payload())->assertCreated()->json('data');
        $medicationId = (int) $created['id'];

        $prefix = sys_get_temp_dir().DIRECTORY_SEPARATOR.'medication-update-'.bin2hex(random_bytes(12));
        $workers = [];
        try {
            foreach (['Concurrent instruction A', 'Concurrent instruction B'] as $index => $instructions) {
                $workers[] = $this->startUpdateWorker(
                    (string) $caregiver->id, (string) $patient, (string) $medicationId,
                    $instructions, $prefix, (string) ($index + 1),
                );
            }
            $this->awaitReady($prefix.'.ready.1');
            $this->awaitReady($prefix.'.ready.2');
            file_put_contents($prefix.'.start', 'go', LOCK_EX);
            $results = $this->awaitWorkers($workers);
            $this->assertSame(['success', 'success'], array_column($results, 'status'));

            $changes = MedicationChangeHistory::query()->where('patient_medication_id', $medicationId)
                ->where('change_type', 'updated')->orderBy('id')->get();
            $this->assertCount(2, $changes);
            $this->assertSame('Take with food', $changes[0]->previous_values['instructions']);
            $this->assertSame($changes[0]->new_values['instructions'], $changes[1]->previous_values['instructions']);
            $this->assertContains($changes[0]->new_values['instructions'], ['Concurrent instruction A', 'Concurrent instruction B']);
            $this->assertContains($changes[1]->new_values['instructions'], ['Concurrent instruction A', 'Concurrent instruction B']);
            $this->assertSame((int) $caregiver->id, (int) $changes[0]->actor_user_id);
            $this->assertSame((int) $caregiver->id, (int) $changes[1]->actor_user_id);
            $this->assertSame($changes[1]->new_values['instructions'], PatientMedication::query()->findOrFail($medicationId)->instructions);
        } finally {
            file_put_contents($prefix.'.start', 'release', LOCK_EX);
            $this->stopWorkers($workers);
            foreach (glob($prefix.'.*') ?: [] as $marker) {
                @unlink($marker);
            }
        }
    }

    private function payload(): array
    {
        return [
            'medication_name' => 'Example medication', 'strength' => '10 mg', 'dosage_value' => '5.0000',
            'dosage_unit' => 'mg', 'route' => 'oral', 'start_date' => '2026-11-19', 'end_date' => null,
            'prescription_source' => 'physician', 'prescription_source_details' => null, 'instructions' => 'Take with food',
            'schedule' => [
                'frequency_type' => 'once_daily', 'frequency_interval' => null, 'scheduled_times' => ['08:00'],
                'scheduled_days' => [], 'timezone' => 'Asia/Riyadh', 'effective_start_date' => '2026-11-19', 'effective_end_date' => null,
            ],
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

    private function startUpdateWorker(string $actorId, string $patientId, string $medicationId, string $instructions, string $prefix, string $workerId): array
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-d', 'xdebug.mode=off', base_path('tests/Fixtures/medication_update_worker.php'), $actorId, $patientId, $medicationId, $instructions, $prefix, $workerId],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
        );
        $this->assertIsResource($process, 'Could not start medication update worker.');
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        return ['process' => $process, 'pipes' => $pipes, 'stdout' => '', 'stderr' => ''];
    }

    private function awaitReady(string $path): void
    {
        $deadline = microtime(true) + 30;
        while (! is_file($path) && microtime(true) < $deadline) {
            usleep(10_000);
        }
        $this->assertFileExists($path, 'Timed out waiting for a medication update worker.');
    }

    private function awaitWorkers(array &$workers): array
    {
        $deadline = microtime(true) + 45;
        $results = [];
        foreach ($workers as &$worker) {
            $finalStatus = null;
            while (microtime(true) < $deadline) {
                $worker['stdout'] .= stream_get_contents($worker['pipes'][1]);
                $worker['stderr'] .= stream_get_contents($worker['pipes'][2]);
                $status = proc_get_status($worker['process']);
                if (! $status['running']) {
                    $finalStatus = $status;
                    break;
                }
                usleep(10_000);
            }
            $worker['stdout'] .= stream_get_contents($worker['pipes'][1]);
            $worker['stderr'] .= stream_get_contents($worker['pipes'][2]);
            $closeCode = proc_close($worker['process']);
            $worker['process'] = null;
            foreach ([1, 2] as $pipe) {
                if (is_resource($worker['pipes'][$pipe])) {
                    fclose($worker['pipes'][$pipe]);
                }
                $worker['pipes'][$pipe] = null;
            }
            $exit = is_array($finalStatus) && $finalStatus['exitcode'] >= 0 ? $finalStatus['exitcode'] : $closeCode;
            $this->assertNotNull($finalStatus, 'Medication update workers did not exit before the deadline.');
            $this->assertSame(0, $exit, 'Medication update worker failed: '.$worker['stderr'].' '.$worker['stdout']);
            $result = json_decode(trim($worker['stdout']), true);
            $this->assertIsArray($result, 'Medication update worker returned invalid output. '.$worker['stdout']);
            $this->assertTrue($result['transaction_closed']);
            $results[] = $result;
        }
        unset($worker);

        return $results;
    }

    private function stopWorkers(array &$workers): void
    {
        foreach ($workers as &$worker) {
            if (isset($worker['process']) && is_resource($worker['process'])) {
                @proc_terminate($worker['process']);
                @proc_close($worker['process']);
            }
            $worker['process'] = null;
            foreach ([1, 2] as $pipe) {
                if (isset($worker['pipes'][$pipe]) && is_resource($worker['pipes'][$pipe])) {
                    fclose($worker['pipes'][$pipe]);
                }
                $worker['pipes'][$pipe] = null;
            }
        }
        unset($worker);
    }
}
