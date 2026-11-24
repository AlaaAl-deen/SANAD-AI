<?php

namespace Tests\Feature\HealthData;

use App\Models\User;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\CareRelationshipStatus;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\CareNetwork\Models\CareRelationship;
use App\Modules\CareNetwork\Models\CareRelationshipPermission;
use App\Modules\HealthData\Application\HealthReadingManager;
use App\Modules\HealthData\Models\BloodPressureReading;
use App\Modules\HealthData\Models\HealthReadingCorrection;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\MySqlIntegrationTestCase;

final class MySqlHealthDataIntegrationTest extends MySqlIntegrationTestCase
{
    use DatabaseMigrations;

    /** @var array<int, true> */
    private array $createdBloodPressureReadingIds = [];

    /** @var array<int, true> */
    private array $createdBloodGlucoseReadingIds = [];

    protected function setUp(): void
    {
        // createApplication() in MySqlIntegrationTestCase enforces the guard
        // before DatabaseMigrations performs any migration or connection work.
        parent::setUp();

        $this->assertSame('sanad_ai_test', DB::connection()->getDatabaseName());
        $this->assertSame('mysql', DB::connection()->getDriverName());
    }

    protected function tearDown(): void
    {
        $this->cleanupCreatedReadings();

        parent::tearDown();
    }

    public function test_mysql_recording_history_details_corrections_and_transaction_rollback(): void
    {
        [$patientOwner, $patient] = $this->patient();
        $this->actingAs($patientOwner, 'sanctum');
        $this->assertInstanceOf(PatientDataAccessContract::class, app(PatientDataAccessContract::class));

        $pressureResponse = $this->postJson($this->url($patient, 'blood-pressure'), [
            'systolic' => 121, 'diastolic' => 79, 'pulse' => 68,
            'measured_at' => now('UTC')->format('Y-m-d\\TH:i:s\\Z'), 'measured_at_timezone' => 'UTC', 'notes' => 'private clinical note',
            'patient_id' => 999999, 'recorded_by' => 999999,
        ]);
        $pressure = $pressureResponse->json('data');
        if (isset($pressure['id'])) {
            $this->trackBloodPressureReading((int) $pressure['id']);
        }
        $pressureResponse->assertCreated();

        $mgdlResponse = $this->postJson($this->url($patient, 'blood-glucose'), [
            'value' => '104.125', 'unit' => 'mg/dL', 'context' => 'fasting',
            'measured_at' => now('UTC')->subMinute()->format('Y-m-d\\TH:i:s\\Z'), 'measured_at_timezone' => 'UTC',
        ]);
        $mgdl = $mgdlResponse->json('data');
        if (isset($mgdl['id'])) {
            $this->trackBloodGlucoseReading((int) $mgdl['id']);
        }
        $mgdlResponse->assertCreated();

        $mmolResponse = $this->postJson($this->url($patient, 'blood-glucose'), [
            'value' => '5.275', 'unit' => 'mmol/L', 'context' => 'after_meal',
            'measured_at' => now('UTC')->subMinutes(2)->format('Y-m-d\\TH:i:s\\Z'), 'measured_at_timezone' => 'UTC',
        ]);
        $mmol = $mmolResponse->json('data');
        if (isset($mmol['id'])) {
            $this->trackBloodGlucoseReading((int) $mmol['id']);
        }
        $mmolResponse->assertCreated();

        $this->assertSame($patient, (int) $pressure['patient_id']);
        $this->assertSame((int) $patientOwner->id, (int) $pressure['recorded_by']);
        $this->assertSame('mmHg', $pressure['unit']);
        $this->assertSame('104.125', $mgdl['value']);
        $this->assertSame('mg/dL', $mgdl['unit']);
        $this->assertSame('5.275', $mmol['value']);
        $this->assertSame('mmol/L', $mmol['unit']);

        $this->getJson($this->url($patient, 'blood-pressure'))
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $pressure['id']);
        $this->getJson($this->url($patient, 'blood-pressure/'.$pressure['id']))
            ->assertOk()->assertJsonPath('data.patient_id', $patient)->assertJsonPath('data.recorded_by', $patientOwner->id);
        $this->getJson($this->url($patient, 'blood-glucose'))
            ->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.unit', 'mg/dL');
        $this->getJson($this->url($patient, 'blood-glucose/'.$mmol['id']))
            ->assertOk()->assertJsonPath('data.value', '5.275')->assertJsonPath('data.context', 'after_meal');

        $this->putJson($this->url($patient, 'blood-pressure/'.$pressure['id']), ['systolic' => 123, 'patient_id' => 999999, 'recorded_by' => 999999])
            ->assertOk()->assertJsonPath('data.patient_id', $patient)->assertJsonPath('data.recorded_by', $patientOwner->id);
        $this->putJson($this->url($patient, 'blood-pressure/'.$pressure['id']), ['diastolic' => 81])
            ->assertOk();

        $freshPressure = BloodPressureReading::query()->findOrFail($pressure['id']);
        $this->assertSame(123, (int) $freshPressure->systolic);
        $this->assertSame(81, (int) $freshPressure->diastolic);
        $this->assertSame($patient, (int) $freshPressure->patient_id);
        $this->assertSame((int) $patientOwner->id, (int) $freshPressure->recorded_by);
        $history = HealthReadingCorrection::query()->where('reading_type', 'blood_pressure')->orderBy('id')->get();
        $this->assertCount(2, $history);
        $this->assertSame(121, (int) $history[0]->previous_values['systolic']);
        $this->assertSame(123, (int) $history[0]->corrected_values['systolic']);
        $this->assertSame(79, (int) $history[1]->previous_values['diastolic']);
        $this->assertSame(81, (int) $history[1]->corrected_values['diastolic']);
        $this->assertSame((int) $patientOwner->id, (int) $history[0]->corrected_by);
        $auditMetadata = DB::table('audit_logs')->where('subject_type', 'health_reading')->orderByDesc('id')->value('metadata');
        $this->assertSame(['profile_id' => $patient], json_decode((string) $auditMetadata, true));
        $this->assertStringNotContainsString('private clinical note', (string) $auditMetadata);

        $beforeTimestampCorrection = BloodPressureReading::query()->findOrFail($pressure['id']);
        $oldMeasuredAt = $beforeTimestampCorrection->getRawOriginal('measured_at');
        app(HealthReadingManager::class)->correct($patientOwner, 'blood_pressure', (int) $pressure['id'], [
            'measured_at' => '2026-11-24T09:30:00+03:00', 'measured_at_timezone' => 'Asia/Riyadh',
        ]);
        $timestampHistory = HealthReadingCorrection::query()
            ->where('reading_type', 'blood_pressure')->where('reading_id', $pressure['id'])
            ->orderByDesc('id')->firstOrFail();
        $this->assertSame($oldMeasuredAt, $timestampHistory->previous_values['measured_at']);
        $this->assertSame('UTC', $timestampHistory->previous_values['measured_at_timezone']);
        $this->assertSame('resolved', $timestampHistory->previous_values['timestamp_status']);
        $this->assertSame('2026-11-24 06:30:00', $timestampHistory->corrected_values['measured_at']);
        $this->assertSame('Asia/Riyadh', $timestampHistory->corrected_values['measured_at_timezone']);
        $this->assertSame('resolved', $timestampHistory->corrected_values['timestamp_status']);

        $this->expectException(QueryException::class);
        try {
            app(HealthReadingManager::class)->correct($patientOwner, 'blood_pressure', (int) $pressure['id'], ['systolic' => 70000]);
        } catch (QueryException $exception) {
            $this->assertSame(3, HealthReadingCorrection::query()->where('reading_type', 'blood_pressure')->count(), 'A failed reading update must roll back its correction row.');
            $this->assertSame(123, (int) BloodPressureReading::query()->findOrFail($pressure['id'])->systolic);
            throw $exception;
        }
        $this->expectException(\LogicException::class);
        $history->firstOrFail()->delete();
    }

    public function test_mysql_caregiver_permissions_inactive_accounts_terminated_relationships_and_idor(): void
    {
        [$patientOwner, $patient] = $this->patient();
        [$caregiver] = $this->caregiver();
        $relationship = CareRelationship::query()->create([
            'patient_profile_id' => $patient,
            'caregiver_user_id' => $caregiver->id,
            'status' => CareRelationshipStatus::Active->value,
            'activated_at' => now(),
        ]);
        $this->grant($relationship, PermissionGroup::HealthDataView);

        $this->actingAs($patientOwner, 'sanctum');
        $reading = app(HealthReadingManager::class)->recordPressure($patientOwner, $patient, [
            'systolic' => 118, 'diastolic' => 77,
            'measured_at' => now('UTC')->format('Y-m-d\\TH:i:s\\Z'), 'measured_at_timezone' => 'UTC',
        ]);
        $this->trackBloodPressureReading((int) $reading->id);

        $this->actingAs($caregiver, 'sanctum');
        $this->getJson($this->url($patient, 'blood-pressure/'.$reading->id))->assertOk();
        $this->postJson($this->url($patient, 'blood-pressure'), [
            'systolic' => 119, 'diastolic' => 78,
            'measured_at' => now('UTC')->format('Y-m-d\\TH:i:s\\Z'), 'measured_at_timezone' => 'UTC',
        ])->assertForbidden();
        $this->assertSame(1, BloodPressureReading::query()->where('patient_id', $patient)->count());

        $this->grant($relationship, PermissionGroup::HealthDataRecord);
        $recordResponse = $this->postJson($this->url($patient, 'blood-pressure'), [
            'systolic' => 119, 'diastolic' => 78,
            'measured_at' => now('UTC')->format('Y-m-d\\TH:i:s\\Z'), 'measured_at_timezone' => 'UTC',
        ]);
        $recordData = $recordResponse->json('data');
        if (isset($recordData['id'])) {
            $this->trackBloodPressureReading((int) $recordData['id']);
        }
        $recordResponse->assertCreated();
        $this->getJson($this->url($patient, 'blood-pressure/'.$reading->id))->assertOk();

        [, $otherPatient] = $this->patient();
        $this->getJson($this->url($otherPatient, 'blood-pressure/'.$reading->id))->assertForbidden();

        $relationship->forceFill(['status' => CareRelationshipStatus::Terminated->value, 'terminated_at' => now(), 'terminated_by_user_id' => $patientOwner->id])->save();
        $this->getJson($this->url($patient, 'blood-pressure/'.$reading->id))->assertForbidden();
        $this->postJson($this->url($patient, 'blood-pressure'), [
            'systolic' => 120, 'diastolic' => 80,
            'measured_at' => now('UTC')->format('Y-m-d\\TH:i:s\\Z'), 'measured_at_timezone' => 'UTC',
        ])->assertForbidden();
        // Restore the row before DatabaseMigrations rolls back: the existing
        // CareNetwork migration intentionally refuses rollback with history.
        $relationship->forceFill(['status' => CareRelationshipStatus::Active->value, 'terminated_at' => null, 'terminated_by_user_id' => null])->save();

        $caregiver->forceFill(['status' => 'inactive'])->save();
        $this->getJson($this->url($patient, 'blood-pressure'))->assertForbidden();
        $this->assertFalse(app(HealthReadingManager::class)->canAccess($caregiver, $patient));
        $this->actingAs($patientOwner, 'sanctum');
        $patientOwner->forceFill(['status' => 'inactive'])->save();
        $this->getJson($this->url($patient, 'blood-pressure'))->assertForbidden();
        $this->assertFalse(app(HealthReadingManager::class)->canAccess($patientOwner, $patient));
        $patientOwner->forceFill(['status' => 'active'])->save();
        $caregiver->forceFill(['status' => 'active'])->save();
    }

    public function test_mysql_schema_has_patient_actor_and_correction_foreign_keys(): void
    {
        foreach (['blood_pressure_readings', 'blood_glucose_readings', 'health_reading_corrections'] as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }

        $database = DB::connection()->getDatabaseName();
        $foreignKeys = DB::select(
            'SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name, REFERENCED_TABLE_NAME AS referenced_table FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
            [$database],
        );
        $references = array_map(static fn (object $row): array => [$row->table_name, $row->column_name, $row->referenced_table], $foreignKeys);
        $this->assertContains(['blood_pressure_readings', 'patient_id', 'patient_profiles'], $references);
        $this->assertContains(['blood_pressure_readings', 'recorded_by', 'users'], $references);
        $this->assertContains(['health_reading_corrections', 'blood_pressure_reading_id', 'blood_pressure_readings'], $references);
        $this->assertContains(['health_reading_corrections', 'blood_glucose_reading_id', 'blood_glucose_readings'], $references);
    }

    public function test_concurrent_mysql_corrections_serialize_into_a_complete_history_chain(): void
    {
        [$actor, $patient] = $this->patient();
        $this->actingAs($actor, 'sanctum');
        $reading = app(HealthReadingManager::class)->recordPressure($actor, $patient, [
            'systolic' => 120, 'diastolic' => 80,
            'measured_at' => now('UTC')->format('Y-m-d\\TH:i:s\\Z'), 'measured_at_timezone' => 'UTC',
        ]);
        $this->trackBloodPressureReading((int) $reading->id);

        $prefix = sys_get_temp_dir().DIRECTORY_SEPARATOR.'healthdata-correction-'.bin2hex(random_bytes(12));
        $workers = [];
        try {
            foreach ([122, 124] as $value) {
                $workers[] = $this->startCorrectionWorker((string) $actor->id, (string) $reading->id, (string) $value, $prefix, (string) $value);
            }

            $this->awaitCorrectionMarker($prefix.'.ready.122');
            $this->awaitCorrectionMarker($prefix.'.ready.124');
            file_put_contents($prefix.'.start', 'go', LOCK_EX);
            $results = $this->awaitCorrectionWorkers($workers);
            $this->assertSame(['success', 'success'], array_column($results, 'status'));

            $history = HealthReadingCorrection::query()->where('reading_id', $reading->id)->orderBy('id')->get();
            $this->assertCount(2, $history);
            $this->assertSame(120, (int) $history[0]->previous_values['systolic']);
            $this->assertSame((int) $history[0]->corrected_values['systolic'], (int) $history[1]->previous_values['systolic']);
            $this->assertContains((int) $history[0]->corrected_values['systolic'], [122, 124]);
            $this->assertContains((int) $history[1]->corrected_values['systolic'], [122, 124]);
            $this->assertSame((int) $actor->id, (int) $history[0]->corrected_by);
            $this->assertSame((int) $actor->id, (int) $history[1]->corrected_by);
            $this->assertSame($patient, (int) $reading->fresh()->patient_id);
            $this->assertSame((int) $actor->id, (int) $reading->fresh()->recorded_by);
        } finally {
            file_put_contents($prefix.'.start', 'release', LOCK_EX);
            $this->stopCorrectionWorkers($workers);
            foreach (glob($prefix.'.*') ?: [] as $marker) {
                @unlink($marker);
            }
        }
    }

    private function url(int $patient, string $suffix = ''): string
    {
        return "/api/v1/patient-profiles/{$patient}/health-data".($suffix === '' ? '' : '/'.$suffix);
    }

    private function trackBloodPressureReading(int $id): void
    {
        $this->createdBloodPressureReadingIds[$id] = true;
    }

    private function trackBloodGlucoseReading(int $id): void
    {
        $this->createdBloodGlucoseReadingIds[$id] = true;
    }

    private function cleanupCreatedReadings(): void
    {
        if ($this->createdBloodPressureReadingIds === [] && $this->createdBloodGlucoseReadingIds === []) {
            return;
        }

        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mysql' || $connection->getDatabaseName() !== 'sanad_ai_test') {
            throw new \LogicException('Refusing to clean up readings outside the isolated MySQL test database.');
        }

        $bloodPressureIds = array_keys($this->createdBloodPressureReadingIds);
        $bloodGlucoseIds = array_keys($this->createdBloodGlucoseReadingIds);

        $connection->transaction(function () use ($connection, $bloodPressureIds, $bloodGlucoseIds): void {
            if ($bloodPressureIds !== []) {
                $connection->table('health_reading_corrections')
                    ->whereIn('blood_pressure_reading_id', $bloodPressureIds)
                    ->delete();
            }
            if ($bloodGlucoseIds !== []) {
                $connection->table('health_reading_corrections')
                    ->whereIn('blood_glucose_reading_id', $bloodGlucoseIds)
                    ->delete();
            }
            if ($bloodPressureIds !== []) {
                $connection->table('blood_pressure_readings')->whereIn('id', $bloodPressureIds)->delete();
            }
            if ($bloodGlucoseIds !== []) {
                $connection->table('blood_glucose_readings')->whereIn('id', $bloodGlucoseIds)->delete();
            }
        });
    }

    /** @return array{User, int} */
    private function patient(): array
    {
        $user = User::factory()->create();
        $profile = PersonalProfile::query()->create([
            'user_id' => $user->id, 'full_name' => 'Health Data Patient',
            'date_of_birth' => '1950-01-01', 'gender' => 'female', 'profile_completion_status' => 'complete',
        ]);
        $patient = PatientProfile::query()->create([
            'personal_profile_id' => $profile->id, 'patient_number' => 'HD'.Str::upper(Str::random(8)),
            'created_by_user_id' => $user->id,
        ]);

        return [$user, (int) $patient->id];
    }

    /** @return array{User} */
    private function caregiver(): array
    {
        $user = User::factory()->create();
        $profile = PersonalProfile::query()->create([
            'user_id' => $user->id, 'full_name' => 'Health Data Caregiver',
            'date_of_birth' => '1980-01-01', 'gender' => 'female', 'profile_completion_status' => 'incomplete',
        ]);
        app(InitialRoleSelectionContract::class)->replaceForProfile((int) $profile->id, ['caregiver']);
        DB::transaction(function () use ($profile): void {
            $locked = PersonalProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $locked->profile_completion_status = 'complete';
            $locked->role_selection_locked_at = now();
            $locked->save();
        });
        DB::table('caregiver_profiles')->insert([
            'personal_profile_id' => $profile->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$user];
    }

    private function grant(CareRelationship $relationship, PermissionGroup $permission): void
    {
        CareRelationshipPermission::query()->create([
            'care_relationship_id' => $relationship->id,
            'permission_group' => $permission->value,
        ]);
    }

    private function startCorrectionWorker(string $actorId, string $readingId, string $value, string $prefix, string $id): array
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-d', 'xdebug.mode=off', base_path('tests/Fixtures/healthdata_correction_worker.php'), $actorId, $readingId, $value, $prefix, $id],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
        );
        $this->assertIsResource($process, 'Could not start HealthData correction worker.');
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        return ['process' => $process, 'pipes' => $pipes, 'stdout' => '', 'stderr' => ''];
    }

    private function awaitCorrectionMarker(string $path): void
    {
        $deadline = microtime(true) + 30;
        while (! is_file($path) && microtime(true) < $deadline) {
            usleep(10_000);
        }
        $this->assertFileExists($path, 'Timed out waiting for concurrent correction worker readiness.');
    }

    private function awaitCorrectionWorkers(array &$workers): array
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
            $exit = is_array($finalStatus) && $finalStatus['exitcode'] >= 0 ? $finalStatus['exitcode'] : $closeCode;
            foreach ([1, 2] as $pipe) {
                if (is_resource($worker['pipes'][$pipe])) {
                    fclose($worker['pipes'][$pipe]);
                }
                $worker['pipes'][$pipe] = null;
            }
            $this->assertNotNull($finalStatus, 'Correction workers did not exit before the deadline.');
            $this->assertSame(0, $exit, 'Correction worker failed: '.$worker['stderr'].' '.$worker['stdout']);
            $result = json_decode(trim($worker['stdout']), true);
            $this->assertIsArray($result, 'Correction worker returned invalid output. '.$worker['stdout']);
            $results[] = $result;
        }
        unset($worker);

        return $results;
    }

    private function stopCorrectionWorkers(array &$workers): void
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
