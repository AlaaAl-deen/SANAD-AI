<?php

namespace Tests\Feature\MedicationAdherence;

use App\Models\User;
use App\Modules\MedicationAdherence\Application\DoseOccurrenceManager;
use App\Modules\MedicationAdherence\Models\DoseOccurrence;
use App\Modules\MedicationAdherence\Models\DoseReminder;
use App\Modules\MedicationManagement\Models\MedicationSchedule;
use App\Modules\MedicationManagement\Models\PatientMedication;
use App\Modules\Notifications\Domain\InAppNotificationType;
use App\Modules\Notifications\Models\InAppNotification;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\MySqlIntegrationTestCase;

final class MySqlMedicationAdherenceIntegrationTest extends MySqlIntegrationTestCase
{
    use DatabaseMigrations;

    public function test_guarded_connection_and_adherence_schema_constraints_are_present(): void
    {
        $this->assertSame('sanad_ai_test', DB::connection()->getDatabaseName());
        $indexes = collect(Schema::getIndexes('dose_occurrences'))->pluck('name')->all();
        $this->assertContains('dose_occurrences_schedule_time_unique', $indexes);
        $this->assertContains('dose_occurrences_patient_time_status_index', $indexes);
        $this->assertContains('dose_occurrences_status_time_index', $indexes);

        $reminderIndexes = collect(Schema::getIndexes('dose_reminders'))->pluck('name')->all();
        $this->assertContains('dose_reminders_occurrence_type_unique', $reminderIndexes);
        $this->assertContains('dose_reminders_due_index', $reminderIndexes);
        $this->assertTrue(Schema::hasColumn('dose_reminders', 'recipient_account_id'));
        $this->assertTrue(Schema::hasColumn('dose_reminders', 'recipient_snapshot_state'));
        $this->assertSame('mysql', DB::connection()->getDriverName());
    }

    public function test_recipient_snapshot_is_committed_before_dispatch_and_survives_worker_interruption(): void
    {
        [$owner, $patient, $reminder, $dose] = $this->dueReminder();
        $prefix = sys_get_temp_dir().DIRECTORY_SEPARATOR.'adherence-recipient-interruption-'.bin2hex(random_bytes(10));
        $worker = null;

        try {
            $worker = $this->startReminderWorker('interrupt', $prefix, 'one');
            $result = $this->awaitReminderWorker($worker, 30);
            $this->assertSame(86, $result['exit_code'], $result['stderr']);
            $this->assertFileExists($prefix.'.dispatching');
            $this->assertSame((int) $owner->id, (int) $reminder->fresh()->recipient_account_id);
            $this->assertSame('SNAPSHOTTED', $reminder->fresh()->recipient_snapshot_state);
            $this->assertSame('PENDING', $reminder->fresh()->status);
            $this->assertSame(0, (int) $reminder->fresh()->attempts);
            $this->assertDatabaseCount('in_app_notifications', 0);

            $newOwner = User::factory()->create();
            DB::table('personal_profiles')->where('user_id', $owner->id)->update(['user_id' => $newOwner->id]);
            app(DoseOccurrenceManager::class)->process();

            $this->assertSame('SENT', $reminder->fresh()->status);
            $this->assertSame((int) $owner->id, (int) $reminder->fresh()->recipient_account_id);
            $this->assertDatabaseHas('in_app_notifications', [
                'recipient_account_id' => $owner->id,
                'type' => InAppNotificationType::MedicationBeforeDose->value,
                'event_key' => 'med-adherence:'.$dose->id.':BEFORE_DOSE',
            ]);
            $this->assertSame(0, InAppNotification::query()->where('recipient_account_id', $newOwner->id)->count());
        } finally {
            $this->stopReminderWorker($worker);
            foreach (glob($prefix.'.*') ?: [] as $marker) {
                @unlink($marker);
            }
        }
    }

    public function test_two_mysql_workers_dispatch_one_reminder_only_once(): void
    {
        [$owner, $patientId, $reminder, $dose] = $this->dueReminder();
        $alternateOwner = User::factory()->create();
        $prefix = sys_get_temp_dir().DIRECTORY_SEPARATOR.'adherence-reminder-race-'.bin2hex(random_bytes(10));
        $workers = [];

        try {
            $workers[] = $this->startReminderWorker('normal', $prefix, 'one', $patientId, (int) $owner->id);
            $workers[] = $this->startReminderWorker('normal', $prefix, 'two', $patientId, (int) $alternateOwner->id);
            $this->awaitReminderMarker($prefix.'.ready.one');
            $this->awaitReminderMarker($prefix.'.ready.two');
            file_put_contents($prefix.'.start', 'go', LOCK_EX);

            foreach ($workers as &$worker) {
                $result = $this->awaitReminderWorker($worker, 45);
                $this->assertSame(0, $result['exit_code'], $result['stderr']);
                $this->assertSame('processed', json_decode(trim($result['stdout']), true)['status'] ?? null);
            }
            unset($worker);

            $this->assertSame('SENT', $reminder->fresh()->status);
            $this->assertSame(1, (int) $reminder->fresh()->attempts);
            $winner = (int) $reminder->fresh()->recipient_account_id;
            $this->assertContains($winner, [(int) $owner->id, (int) $alternateOwner->id]);
            $this->assertSame(1, count(glob($prefix.'.resolved.*') ?: []));
            $this->assertSame(1, count(glob($prefix.'.dispatch.*') ?: []));
            $this->assertSame(1, InAppNotification::query()->where('recipient_account_id', $winner)
                ->where('event_key', 'med-adherence:'.$dose->id.':BEFORE_DOSE')->count());
            $this->assertSame(0, InAppNotification::query()->where('event_key', 'med-adherence:'.$dose->id.':BEFORE_DOSE')->where('recipient_account_id', '<>', $winner)->count());
        } finally {
            file_put_contents($prefix.'.start', 'release', LOCK_EX);
            foreach ($workers as &$worker) {
                $this->stopReminderWorker($worker);
            }
            unset($worker);
            foreach (glob($prefix.'.*') ?: [] as $marker) {
                @unlink($marker);
            }
        }
    }

    public function test_generation_respects_inclusive_earliest_treatment_and_schedule_end_dates(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-22 00:00:00', 'UTC'));
        [$owner, $patient] = $this->boundedMedication('2026-11-22', '2026-11-24', '2026-11-26');

        $created = app(DoseOccurrenceManager::class)->generate();

        $this->assertSame(3, $created);
        $this->assertSame(['2026-11-22', '2026-11-23', '2026-11-24'], DoseOccurrence::query()
            ->where('patient_profile_id', $patient)->orderBy('scheduled_at')->get()
            ->map(fn (DoseOccurrence $dose): string => $dose->scheduled_at->setTimezone('Asia/Riyadh')->toDateString())->all());
    }

    public function test_generation_uses_schedule_end_date_when_it_precedes_the_medication_end_date_and_null_ends_do_not_cap_the_window(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-22 00:00:00', 'UTC'));
        [, $firstPatient] = $this->boundedMedication('2026-11-22', '2026-11-28', '2026-11-24');
        [, $secondPatient] = $this->boundedMedication('2026-11-22', null, null);
        [, $thirdPatient] = $this->boundedMedication('2026-11-22', null, '2026-11-24');

        app(DoseOccurrenceManager::class)->generate();

        $this->assertSame(['2026-11-22', '2026-11-23', '2026-11-24'], DoseOccurrence::query()
            ->where('patient_profile_id', $firstPatient)->orderBy('scheduled_at')->get()
            ->map(fn (DoseOccurrence $dose): string => $dose->scheduled_at->setTimezone('Asia/Riyadh')->toDateString())->all());
        $this->assertSame(7, DoseOccurrence::query()->where('patient_profile_id', $secondPatient)->count());
        $this->assertSame(['2026-11-22', '2026-11-23', '2026-11-24'], DoseOccurrence::query()
            ->where('patient_profile_id', $thirdPatient)->orderBy('scheduled_at')->get()
            ->map(fn (DoseOccurrence $dose): string => $dose->scheduled_at->setTimezone('Asia/Riyadh')->toDateString())->all());
    }

    /** @return array{User, int, DoseReminder, DoseOccurrence} */
    private function dueReminder(): array
    {
        $owner = User::factory()->create();
        $profile = PersonalProfile::query()->create([
            'user_id' => $owner->id,
            'full_name' => 'Adherence MySQL Patient',
            'date_of_birth' => '1950-01-01',
            'gender' => 'female',
            'profile_completion_status' => 'complete',
        ]);
        $patient = PatientProfile::query()->create([
            'personal_profile_id' => $profile->id,
            'patient_number' => 'AD'.Str::upper(Str::random(8)),
            'created_by_user_id' => $owner->id,
        ]);
        $medication = PatientMedication::query()->forceCreate([
            'patient_id' => $patient->id, 'medication_name' => 'Test medicine', 'strength' => '10 mg',
            'dosage_value' => '1.0000', 'dosage_unit' => 'tablet', 'route' => 'oral',
            'start_date' => now()->toDateString(), 'end_date' => null, 'prescription_source' => 'physician',
            'prescription_source_details' => null, 'instructions' => null, 'status' => 'ACTIVE', 'created_by' => $owner->id,
        ]);
        $schedule = MedicationSchedule::query()->forceCreate([
            'patient_medication_id' => $medication->id, 'frequency_type' => 'once_daily', 'frequency_interval' => null,
            'scheduled_times' => ['08:00'], 'scheduled_days' => [], 'timezone' => 'Asia/Riyadh',
            'effective_start_date' => now('Asia/Riyadh')->toDateString(), 'effective_end_date' => null,
        ]);
        $dose = DoseOccurrence::query()->forceCreate([
            'medication_id' => $medication->id, 'medication_schedule_id' => $schedule->id,
            'patient_profile_id' => $patient->id,
            'scheduled_at' => CarbonImmutable::now('UTC')->addMinutes(10)->format('Y-m-d H:i:s'),
            'timezone' => 'Asia/Riyadh', 'grace_period_minutes' => 120, 'status' => 'SCHEDULED',
            'medication_name_snapshot' => 'Test medicine', 'medication_strength_snapshot' => '10 mg',
            'dosage_value_snapshot' => '1.0000', 'dosage_unit_snapshot' => 'tablet', 'route_snapshot' => 'oral',
        ]);
        $reminder = DoseReminder::query()->forceCreate([
            'dose_occurrence_id' => $dose->id, 'reminder_type' => 'BEFORE_DOSE',
            'scheduled_for' => CarbonImmutable::now('UTC')->subMinute()->format('Y-m-d H:i:s'),
            'status' => 'PENDING', 'attempts' => 0, 'recipient_snapshot_state' => 'UNRESOLVED',
        ]);

        return [$owner, (int) $patient->id, $reminder, $dose];
    }

    /** @return array{User, int} */
    private function boundedMedication(string $startDate, ?string $medicationEndDate, ?string $scheduleEndDate): array
    {
        $owner = User::factory()->create();
        $profile = PersonalProfile::query()->create(['user_id' => $owner->id, 'full_name' => 'Bounded Patient', 'date_of_birth' => '1950-01-01', 'gender' => 'female', 'profile_completion_status' => 'complete']);
        $patient = PatientProfile::query()->create(['personal_profile_id' => $profile->id, 'patient_number' => 'BD'.Str::upper(Str::random(8)), 'created_by_user_id' => $owner->id]);
        $medication = PatientMedication::query()->forceCreate(['patient_id' => $patient->id, 'medication_name' => 'Bounded medicine', 'strength' => null, 'dosage_value' => '1.0000', 'dosage_unit' => 'tablet', 'route' => 'oral', 'start_date' => $startDate, 'end_date' => $medicationEndDate, 'prescription_source' => 'physician', 'prescription_source_details' => null, 'instructions' => null, 'status' => 'ACTIVE', 'created_by' => $owner->id]);
        MedicationSchedule::query()->forceCreate(['patient_medication_id' => $medication->id, 'frequency_type' => 'once_daily', 'frequency_interval' => null, 'scheduled_times' => ['20:22'], 'scheduled_days' => [], 'timezone' => 'Asia/Riyadh', 'effective_start_date' => $startDate, 'effective_end_date' => $scheduleEndDate]);

        return [$owner, (int) $patient->id];
    }

    /** @return array{process: resource|false, pipes: array<int, resource>} */
    private function startReminderWorker(string $mode, string $prefix, string $workerId, int $patientId = 0, int $recipientId = 0): array
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-d', 'xdebug.mode=off', base_path('tests/Fixtures/medication_adherence_reminder_worker.php'), $mode, $prefix, $workerId, (string) $patientId, (string) $recipientId],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
        );
        $this->assertIsResource($process, 'Could not start adherence worker.');
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        return ['process' => $process, 'pipes' => $pipes];
    }

    private function awaitReminderMarker(string $path): void
    {
        $deadline = microtime(true) + 30;
        while (! is_file($path) && microtime(true) < $deadline) {
            usleep(10_000);
        }
        $this->assertFileExists($path, 'Timed out waiting for an adherence worker.');
    }

    /** @param array{process: resource|false, pipes: array<int, resource>} $worker @return array{exit_code: int, stdout: string, stderr: string} */
    private function awaitReminderWorker(array &$worker, int $timeout): array
    {
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeout;
        $exitCode = null;
        while (microtime(true) < $deadline) {
            $stdout .= stream_get_contents($worker['pipes'][1]);
            $stderr .= stream_get_contents($worker['pipes'][2]);
            $status = proc_get_status($worker['process']);
            if (! $status['running']) {
                $exitCode = $status['exitcode'];
                break;
            }
            usleep(10_000);
        }
        $stdout .= stream_get_contents($worker['pipes'][1]);
        $stderr .= stream_get_contents($worker['pipes'][2]);
        fclose($worker['pipes'][1]);
        fclose($worker['pipes'][2]);
        if ($exitCode === null) {
            @proc_terminate($worker['process']);
            $this->fail('Adherence worker timed out. '.$stderr);
        }
        $closeCode = proc_close($worker['process']);
        if ($exitCode < 0) {
            $exitCode = $closeCode;
        }

        return ['exit_code' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /** @param array{process: resource|false, pipes: array<int, resource>}|null $worker */
    private function stopReminderWorker(?array &$worker): void
    {
        if ($worker === null || ! is_resource($worker['process'])) {
            return;
        }
        $status = proc_get_status($worker['process']);
        if ($status['running']) {
            @proc_terminate($worker['process']);
        }
        foreach ($worker['pipes'] as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        @proc_close($worker['process']);
        $worker = null;
    }
}
