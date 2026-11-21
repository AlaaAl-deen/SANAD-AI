<?php

namespace Tests\Feature\MedicationAdherence;

use App\Models\User;
use App\Modules\Identity\Contracts\AccountDirectoryContract;
use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\CareNetwork\Domain\CareRelationshipStatus;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\CareNetwork\Models\CareRelationship;
use App\Modules\CareNetwork\Models\CareRelationshipPermission;
use App\Modules\MedicationAdherence\Application\DoseOccurrenceManager;
use App\Modules\MedicationAdherence\Models\DoseOccurrence;
use App\Modules\MedicationAdherence\Models\DoseReminder;
use App\Modules\Notifications\Contracts\InAppNotificationDispatcher;
use App\Modules\Notifications\Application\InAppNotificationWriter;
use App\Modules\Notifications\Domain\InAppNotificationType;
use App\Modules\Notifications\Models\InAppNotification;
use App\Modules\MedicationManagement\Models\MedicationSchedule;
use App\Modules\MedicationManagement\Models\PatientMedication;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Contracts\PatientAuthorizationProfileContract;
use App\Modules\UserManagement\Data\PatientNetworkSummary;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

final class MedicationAdherenceTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-19 05:00:00', 'UTC'));
        $notifications = Mockery::mock(InAppNotificationDispatcher::class);
        $notifications->shouldReceive('dispatch')->andReturn(true);
        $this->app->instance(InAppNotificationDispatcher::class, $notifications);
        $this->app->instance(AuditRecorder::class, Mockery::mock(AuditRecorder::class));
    }

    public function test_process_supports_top_level_invocation(): void
    {
        $this->assertSame(0, DB::connection()->transactionLevel());

        app(DoseOccurrenceManager::class)->process();

        $this->assertSame(0, DB::connection()->transactionLevel());
    }

    public function test_process_rejects_caller_transaction_without_changing_ownership(): void
    {
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['08:10'], 'once_daily');
        app(DoseOccurrenceManager::class)->generate();
        $dose = DoseOccurrence::query()->firstOrFail();

        DB::beginTransaction();
        $level = DB::connection()->transactionLevel();

        try {
            try {
                app(DoseOccurrenceManager::class)->process();
                $this->fail('Processing inside a caller-owned transaction must be rejected.');
            } catch (\LogicException $exception) {
                $this->assertSame('Medication adherence processing must not run inside an existing database transaction.', $exception->getMessage());
            }

            $this->assertSame($level, DB::connection()->transactionLevel());
            $this->assertTrue(DB::transactionLevel() > 0);
            $dose->status = 'DUE';
            $dose->save();
            $this->assertSame('DUE', $dose->fresh()->status);
        } finally {
            DB::rollBack();
        }

        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertSame('SCHEDULED', $dose->fresh()->status);
    }

    public function test_inconsistent_snapshotted_recipient_is_suppressed_without_resolution_or_dispatch(): void
    {
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['08:10'], 'once_daily');
        $manager = app(DoseOccurrenceManager::class);
        $manager->generate();
        $dose = DoseOccurrence::query()->orderBy('scheduled_at')->firstOrFail();
        $reminder = DoseReminder::query()->where('dose_occurrence_id', $dose->id)->where('reminder_type', 'BEFORE_DOSE')->firstOrFail();
        $reminder->forceFill(['recipient_account_id' => null, 'recipient_snapshot_state' => 'SNAPSHOTTED'])->save();

        $patients = Mockery::mock(PatientAuthorizationProfileContract::class);
        $patients->shouldNotReceive('patientSummary');
        $this->app->instance(PatientAuthorizationProfileContract::class, $patients);
        $dispatcher = Mockery::mock(InAppNotificationDispatcher::class);
        $dispatcher->shouldNotReceive('dispatch');
        $this->app->instance(InAppNotificationDispatcher::class, $dispatcher);

        $manager->process();

        $this->assertSame('SUPPRESSED', $reminder->fresh()->status);
        $this->assertSame('recipient_snapshot_inconsistent', $reminder->fresh()->last_error);
        $this->assertDatabaseCount('in_app_notifications', 0);
    }

    public function test_suppressed_reminder_stays_terminal_across_processing_calls(): void
    {
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['08:10'], 'once_daily');
        $manager = app(DoseOccurrenceManager::class);
        $manager->generate();
        $dose = DoseOccurrence::query()->orderBy('scheduled_at')->firstOrFail();
        $reminder = DoseReminder::query()->where('dose_occurrence_id', $dose->id)->where('reminder_type', 'BEFORE_DOSE')->firstOrFail();
        $reminder->forceFill(['status' => 'SUPPRESSED', 'last_error' => 'recipient_identity_ambiguous'])->save();
        $dispatcher = Mockery::mock(InAppNotificationDispatcher::class);
        $dispatcher->shouldNotReceive('dispatch');
        $this->app->instance(InAppNotificationDispatcher::class, $dispatcher);

        $manager->process();
        $manager->process();

        $this->assertSame('SUPPRESSED', $reminder->fresh()->status);
        $this->assertSame('recipient_identity_ambiguous', $reminder->fresh()->last_error);
    }

    public function test_notification_recovery_migration_adds_and_removes_only_event_key_index(): void
    {
        $migrationPath = database_path('migrations/2026_11_20_000001_add_event_key_index_to_in_app_notifications.php');
        $baseMigrationPath = database_path('migrations/2026_11_18_000005_create_in_app_notifications_table.php');
        $migration = file_get_contents($migrationPath);
        $baseMigration = file_get_contents($baseMigrationPath);

        $this->assertIsString($migration);
        $this->assertIsString($baseMigration);
        $this->assertStringContainsString("index('event_key', 'in_app_notifications_event_key_index')", $migration);
        $this->assertStringContainsString("dropIndex('in_app_notifications_event_key_index')", $migration);
        $this->assertStringNotContainsString("dropIndex('in_app_notifications_recipient_event_unique')", $migration);
        $this->assertStringNotContainsString("index('event_key'", $baseMigration);
    }

    public function test_generation_is_idempotent_and_snapshots_grace_period_and_timezone(): void
    {
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['12:00'], 'once_daily');

        $manager = app(DoseOccurrenceManager::class);
        $this->assertSame(7, $manager->generate());
        $this->assertSame(0, $manager->generate());
        $this->assertSame(7, DoseOccurrence::query()->count());
        $dose = DoseOccurrence::query()->firstOrFail();
        $this->assertSame('Asia/Riyadh', $dose->timezone);
        $this->assertSame(120, $dose->grace_period_minutes);
        $this->assertSame(3, DB::table('dose_reminders')->where('dose_occurrence_id', $dose->id)->count());
        $this->actingAs($actor)->getJson("/api/v1/patient-profiles/{$patient}/adherence/doses")
            ->assertOk()->assertJsonPath('data.0.medication.name', 'Test medicine')
            ->assertJsonPath('data.0.medication.dose_amount', '1.0000');
    }

    public function test_schedule_timezone_is_ignored_and_occurrences_use_mecca_time_with_utc_persistence(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-18 20:00:00', 'UTC'));
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['00:30'], 'once_daily', 'America/Los_Angeles');

        app(DoseOccurrenceManager::class)->generate();
        $dose = DoseOccurrence::query()->orderBy('scheduled_at')->firstOrFail();

        $this->assertSame('2026-11-18 21:30:00', $dose->scheduled_at->setTimezone('UTC')->format('Y-m-d H:i:s'));
        $this->assertSame(config('medication_adherence.timezone'), $dose->timezone);
    }

    public function test_invalid_schedule_timezone_does_not_trigger_a_server_timezone_fallback(): void
    {
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['12:00'], 'once_daily', 'Invalid/Timezone');

        app(DoseOccurrenceManager::class)->generate();
        $dose = DoseOccurrence::query()->firstOrFail();

        $this->assertSame('2026-11-19 09:00:00', $dose->scheduled_at->setTimezone('UTC')->format('Y-m-d H:i:s'));
        $this->assertSame('Asia/Riyadh', $dose->timezone);
    }

    public function test_grace_period_uses_the_utc_instant_of_the_mecca_schedule_time(): void
    {
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['08:00'], 'once_daily');
        $manager = app(DoseOccurrenceManager::class);
        $manager->generate();
        $dose = DoseOccurrence::query()->orderBy('scheduled_at')->firstOrFail();

        $this->travelTo(CarbonImmutable::parse('2026-11-19 06:59:00', 'UTC'));
        $manager->process();
        $this->assertSame('DUE', $dose->fresh()->status);

        $this->travelTo(CarbonImmutable::parse('2026-11-19 07:00:00', 'UTC'));
        $manager->process();
        $this->assertSame('MISSED', $dose->fresh()->status);
    }

    public function test_user_supplied_local_and_offset_intake_times_are_normalized_to_utc(): void
    {
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['12:00'], 'once_daily');
        app(DoseOccurrenceManager::class)->generate();
        $doses = DoseOccurrence::query()->orderBy('scheduled_at')->limit(2)->get();
        $this->actingAs($actor);

        app(DoseOccurrenceManager::class)->act($actor, $patient, (int) $doses[0]->id, 'TAKEN', null, '2026-11-19 07:30:00');
        app(DoseOccurrenceManager::class)->act($actor, $patient, (int) $doses[1]->id, 'TAKEN', null, '2026-11-19T07:30:00+03:00');

        $this->assertSame('2026-11-19 04:30:00', $doses[0]->fresh()->actual_intake_at->setTimezone('UTC')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-19 04:30:00', $doses[1]->fresh()->actual_intake_at->setTimezone('UTC')->format('Y-m-d H:i:s'));
    }

    public function test_generated_occurrences_keep_their_medication_context_after_medication_updates(): void
    {
        [$actor, $patient] = $this->patient();
        $medication = $this->medication($actor, $patient, ['12:00'], 'once_daily');
        $manager = app(DoseOccurrenceManager::class);
        $manager->generate();
        $original = DoseOccurrence::query()->where('scheduled_at', '2026-11-19 09:00:00')->firstOrFail();

        $medication->forceFill(['medication_name' => 'Renamed medicine', 'strength' => '20 mg', 'dosage_value' => '2.0000', 'dosage_unit' => 'capsule', 'route' => 'other'])->save();
        $medication->schedule->forceFill(['scheduled_times' => ['13:00']])->save();
        $manager->generate();

        $this->assertSame('Test medicine', $original->fresh()->medication_name_snapshot);
        $this->assertSame('10 mg', $original->fresh()->medication_strength_snapshot);
        $this->assertSame('1.0000', $original->fresh()->dosage_value_snapshot);
        $newOccurrence = DoseOccurrence::query()->where('scheduled_at', '2026-11-19 10:00:00')->firstOrFail();
        $this->assertSame('Renamed medicine', $newOccurrence->medication_name_snapshot);
        $this->assertSame('20 mg', $newOccurrence->medication_strength_snapshot);
        $this->assertSame('2.0000', $newOccurrence->dosage_value_snapshot);
        $this->assertSame('capsule', $newOccurrence->dosage_unit_snapshot);
        $this->assertSame('other', $newOccurrence->route_snapshot);
    }

    public function test_failed_reminders_retry_and_successful_reminders_are_not_dispatched_again(): void
    {
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['08:10'], 'once_daily');
        app(DoseOccurrenceManager::class)->generate();
        $dose = DoseOccurrence::query()->orderBy('scheduled_at')->firstOrFail();
        $reminder = DoseReminder::query()->where('dose_occurrence_id', $dose->id)->where('reminder_type', 'BEFORE_DOSE')->firstOrFail();
        $dispatcher = Mockery::mock(InAppNotificationDispatcher::class);
        $dispatcher->shouldReceive('dispatch')->twice()
            ->with((int) $actor->id, InAppNotificationType::MedicationBeforeDose, 'med-adherence:'.$dose->id.':BEFORE_DOSE')
            ->andReturn(false, true);
        $this->app->instance(InAppNotificationDispatcher::class, $dispatcher);

        app(DoseOccurrenceManager::class)->process();
        $this->assertSame('FAILED', $reminder->fresh()->status);
        $this->assertSame(1, (int) $reminder->fresh()->attempts);
        $this->assertSame('2026-11-19 05:01:00', $reminder->fresh()->next_attempt_at->setTimezone('UTC')->format('Y-m-d H:i:s'));
        app(DoseOccurrenceManager::class)->process();
        $this->assertSame(1, (int) $reminder->fresh()->attempts);
        $this->travelTo(CarbonImmutable::parse('2026-11-19 05:01:00', 'UTC'));
        app(DoseOccurrenceManager::class)->process();

        $this->assertSame('SENT', $reminder->fresh()->status);
        $this->assertSame(2, (int) $reminder->fresh()->attempts);
    }

    public function test_failed_reminder_becomes_terminal_at_the_retry_limit(): void
    {
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['08:10'], 'once_daily');
        app(DoseOccurrenceManager::class)->generate();
        $dose = DoseOccurrence::query()->orderBy('scheduled_at')->firstOrFail();
        $reminder = DoseReminder::query()->where('dose_occurrence_id', $dose->id)->where('reminder_type', 'BEFORE_DOSE')->firstOrFail();
        $reminder->forceFill(['status' => 'FAILED', 'attempts' => 9, 'next_attempt_at' => now('UTC')])->save();
        $dispatcher = Mockery::mock(InAppNotificationDispatcher::class);
        $dispatcher->shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('delivery failed'));
        $this->app->instance(InAppNotificationDispatcher::class, $dispatcher);

        app(DoseOccurrenceManager::class)->process();
        app(DoseOccurrenceManager::class)->process();

        $this->assertSame('EXHAUSTED', $reminder->fresh()->status);
        $this->assertSame(10, (int) $reminder->fresh()->attempts);
        $this->assertNull($reminder->fresh()->next_attempt_at);
    }

    public function test_retry_delays_follow_the_configured_bounded_backoff(): void
    {
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['08:10'], 'once_daily');
        app(DoseOccurrenceManager::class)->generate();
        $dose = DoseOccurrence::query()->orderBy('scheduled_at')->firstOrFail();
        $reminder = DoseReminder::query()->where('dose_occurrence_id', $dose->id)->where('reminder_type', 'DOSE_MISSED')->firstOrFail();
        $dose->forceFill(['status' => 'MISSED', 'missed_at' => now('UTC')])->save();
        $this->travelTo($reminder->scheduled_for);
        $delays = [1, 5, 15, 30, 60, 60, 60, 60, 60];
        $dispatcher = Mockery::mock(InAppNotificationDispatcher::class);
        $dispatcher->shouldReceive('dispatch')->times(10)->andReturn(false);
        $this->app->instance(InAppNotificationDispatcher::class, $dispatcher);

        app(DoseOccurrenceManager::class)->process();
        foreach ($delays as $index => $delay) {
            $this->assertSame('FAILED', $reminder->fresh()->status);
            $this->assertSame(1 + $index, (int) $reminder->fresh()->attempts);
            $dueAt = $reminder->fresh()->next_attempt_at;
            $this->assertSame($delay, (int) CarbonImmutable::parse($reminder->fresh()->updated_at)->diffInMinutes(CarbonImmutable::parse($dueAt)));
            $this->travelTo($dueAt);
            app(DoseOccurrenceManager::class)->process();
        }

        $this->assertSame('EXHAUSTED', $reminder->fresh()->status);
        $this->assertSame(10, (int) $reminder->fresh()->attempts);
        $this->assertNull($reminder->fresh()->next_attempt_at);
        app(DoseOccurrenceManager::class)->process();
        $this->assertSame(10, (int) $reminder->fresh()->attempts);
    }

    public function test_retry_delay_starts_when_dispatch_failure_is_observed(): void
    {
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['08:10'], 'once_daily');
        app(DoseOccurrenceManager::class)->generate();
        $dose = DoseOccurrence::query()->orderBy('scheduled_at')->firstOrFail();
        $reminder = DoseReminder::query()->where('dose_occurrence_id', $dose->id)->where('reminder_type', 'BEFORE_DOSE')->firstOrFail();
        $patients = Mockery::mock(PatientAuthorizationProfileContract::class);
        $patients->shouldReceive('patientSummary')->once()->andReturnUsing(function () use ($patient, $actor): PatientNetworkSummary {
            $this->travelTo(CarbonImmutable::parse('2026-11-19 05:07:00', 'UTC'));

            return new PatientNetworkSummary((int) $patient, (int) $actor->id, 'Patient');
        });
        $this->app->instance(PatientAuthorizationProfileContract::class, $patients);
        $dispatcher = Mockery::mock(InAppNotificationDispatcher::class);
        $dispatcher->shouldReceive('dispatch')->once()->andReturn(false);
        $this->app->instance(InAppNotificationDispatcher::class, $dispatcher);

        app(DoseOccurrenceManager::class)->process();

        $this->assertSame('2026-11-19 05:08:00', $reminder->fresh()->next_attempt_at->setTimezone('UTC')->format('Y-m-d H:i:s'));
    }

    public function test_notification_and_reminder_state_rollback_together_and_retry_is_idempotent(): void
    {
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['08:10'], 'once_daily');
        app(DoseOccurrenceManager::class)->generate();
        $dose = DoseOccurrence::query()->orderBy('scheduled_at')->firstOrFail();
        $reminder = DoseReminder::query()->where('dose_occurrence_id', $dose->id)->where('reminder_type', 'BEFORE_DOSE')->firstOrFail();

        $accounts = Mockery::mock(AccountDirectoryContract::class);
        $accounts->shouldReceive('isActiveAccountId')->with((int) $actor->id)->andReturn(true);
        $this->app->instance(AccountDirectoryContract::class, $accounts);
        $this->app->instance(InAppNotificationDispatcher::class, app(InAppNotificationWriter::class));
        $patients = Mockery::mock(PatientAuthorizationProfileContract::class);
        $patients->shouldReceive('patientSummary')->with((int) $patient)->andReturn(new PatientNetworkSummary((int) $patient, (int) $actor->id, 'Patient'));
        $this->app->instance(PatientAuthorizationProfileContract::class, $patients);

        $failReminderSave = true;
        DB::listen(static function (QueryExecuted $query) use (&$failReminderSave): void {
            if ($failReminderSave && str_starts_with(strtolower(ltrim($query->sql)), 'update "dose_reminders"')
                && str_contains(strtolower($query->sql), '"attempts"')) {
                $failReminderSave = false;
                throw new \RuntimeException('simulated reminder persistence failure');
            }
        });
        app(DoseOccurrenceManager::class)->process();
        $this->assertSame('PENDING', $reminder->fresh()->status);
        $this->assertSame((int) $actor->id, (int) $reminder->fresh()->recipient_account_id);
        $this->assertSame('SNAPSHOTTED', $reminder->fresh()->recipient_snapshot_state);
        $this->assertDatabaseCount('in_app_notifications', 0);

        $newOwner = User::factory()->create();
        DB::table('personal_profiles')->where('user_id', $actor->id)->update(['user_id' => $newOwner->id]);
        app(DoseOccurrenceManager::class)->process();
        $this->assertSame('SENT', $reminder->fresh()->status);
        $this->assertSame((int) $actor->id, (int) $reminder->fresh()->recipient_account_id);
        $this->assertDatabaseCount('in_app_notifications', 1);
        $this->assertDatabaseHas('in_app_notifications', [
            'recipient_account_id' => $actor->id,
            'type' => InAppNotificationType::MedicationBeforeDose->value,
            'event_key' => 'med-adherence:'.$dose->id.':BEFORE_DOSE',
        ]);
    }

    public function test_durable_matching_notification_is_recognized_without_inserting_a_duplicate(): void
    {
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['08:10'], 'once_daily');
        app(DoseOccurrenceManager::class)->generate();
        $dose = DoseOccurrence::query()->orderBy('scheduled_at')->firstOrFail();
        $reminder = DoseReminder::query()->where('dose_occurrence_id', $dose->id)->where('reminder_type', 'BEFORE_DOSE')->firstOrFail();
        $eventKey = 'med-adherence:'.$dose->id.':BEFORE_DOSE';
        $reminder->forceFill(['status' => 'FAILED', 'attempts' => 1, 'next_attempt_at' => now('UTC'), 'recipient_account_id' => $actor->id])->save();
        InAppNotification::query()->create([
            'recipient_account_id' => $actor->id,
            'type' => InAppNotificationType::MedicationBeforeDose->value,
            'event_key' => $eventKey,
            'payload' => [],
        ]);
        $this->useDatabaseNotificationWriter($actor);
        $patients = Mockery::mock(PatientAuthorizationProfileContract::class);
        $patients->shouldNotReceive('patientSummary');
        $this->app->instance(PatientAuthorizationProfileContract::class, $patients);

        app(DoseOccurrenceManager::class)->process();

        $this->assertSame('SENT', $reminder->fresh()->status);
        $this->assertSame(2, (int) $reminder->fresh()->attempts);
        $this->assertSame(1, InAppNotification::query()->where('recipient_account_id', $actor->id)->where('event_key', $eventKey)->count());
    }

    public function test_legacy_reminder_recovers_a_single_exact_notification_recipient(): void
    {
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['08:10'], 'once_daily');
        app(DoseOccurrenceManager::class)->generate();
        $dose = DoseOccurrence::query()->orderBy('scheduled_at')->firstOrFail();
        $reminder = DoseReminder::query()->where('dose_occurrence_id', $dose->id)->where('reminder_type', 'BEFORE_DOSE')->firstOrFail();
        $eventKey = 'med-adherence:'.$dose->id.':BEFORE_DOSE';
        $reminder->forceFill([
            'status' => 'FAILED', 'attempts' => 2, 'next_attempt_at' => now('UTC'),
            'recipient_account_id' => null, 'recipient_snapshot_state' => 'LEGACY_UNKNOWN',
        ])->save();
        InAppNotification::query()->create([
            'recipient_account_id' => $actor->id,
            'type' => InAppNotificationType::MedicationBeforeDose->value,
            'event_key' => $eventKey,
            'payload' => [],
        ]);
        $this->useDatabaseNotificationWriter($actor);
        $patients = Mockery::mock(PatientAuthorizationProfileContract::class);
        $patients->shouldNotReceive('patientSummary');
        $this->app->instance(PatientAuthorizationProfileContract::class, $patients);

        app(DoseOccurrenceManager::class)->process();

        $this->assertSame('SENT', $reminder->fresh()->status);
        $this->assertSame((int) $actor->id, (int) $reminder->fresh()->recipient_account_id);
        $this->assertSame('SNAPSHOTTED', $reminder->fresh()->recipient_snapshot_state);
        $this->assertSame(1, InAppNotification::query()->where('event_key', $eventKey)->count());
    }

    public function test_legacy_reminder_with_ambiguous_notification_recipients_is_suppressed(): void
    {
        [$actor, $patient] = $this->patient();
        [$secondRecipient] = $this->patient();
        $this->medication($actor, $patient, ['08:10'], 'once_daily');
        app(DoseOccurrenceManager::class)->generate();
        $dose = DoseOccurrence::query()->orderBy('scheduled_at')->firstOrFail();
        $reminder = DoseReminder::query()->where('dose_occurrence_id', $dose->id)->where('reminder_type', 'BEFORE_DOSE')->firstOrFail();
        $eventKey = 'med-adherence:'.$dose->id.':BEFORE_DOSE';
        $reminder->forceFill([
            'status' => 'FAILED', 'attempts' => 2, 'next_attempt_at' => now('UTC'),
            'recipient_account_id' => null, 'recipient_snapshot_state' => 'LEGACY_UNKNOWN',
        ])->save();
        foreach ([$actor, $secondRecipient] as $recipient) {
            InAppNotification::query()->create([
                'recipient_account_id' => $recipient->id,
                'type' => InAppNotificationType::MedicationBeforeDose->value,
                'event_key' => $eventKey,
                'payload' => [],
            ]);
        }
        $dispatcher = Mockery::mock(InAppNotificationDispatcher::class);
        $dispatcher->shouldNotReceive('dispatch');
        $this->app->instance(InAppNotificationDispatcher::class, $dispatcher);

        app(DoseOccurrenceManager::class)->process();

        $this->assertSame('SUPPRESSED', $reminder->fresh()->status);
        $this->assertSame('recipient_identity_ambiguous', $reminder->fresh()->last_error);
        $this->assertNull($reminder->fresh()->recipient_account_id);
    }

    public function test_legacy_reminder_without_recoverable_recipient_is_suppressed(): void
    {
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['08:10'], 'once_daily');
        app(DoseOccurrenceManager::class)->generate();
        $dose = DoseOccurrence::query()->orderBy('scheduled_at')->firstOrFail();
        $reminder = DoseReminder::query()->where('dose_occurrence_id', $dose->id)->where('reminder_type', 'BEFORE_DOSE')->firstOrFail();
        $reminder->forceFill([
            'status' => 'FAILED', 'attempts' => 2, 'next_attempt_at' => now('UTC'),
            'recipient_account_id' => null, 'recipient_snapshot_state' => 'LEGACY_UNKNOWN',
        ])->save();
        $dispatcher = Mockery::mock(InAppNotificationDispatcher::class);
        $dispatcher->shouldNotReceive('dispatch');
        $this->app->instance(InAppNotificationDispatcher::class, $dispatcher);
        $patients = Mockery::mock(PatientAuthorizationProfileContract::class);
        $patients->shouldNotReceive('patientSummary');
        $this->app->instance(PatientAuthorizationProfileContract::class, $patients);

        app(DoseOccurrenceManager::class)->process();

        $this->assertSame('SUPPRESSED', $reminder->fresh()->status);
        $this->assertSame('recipient_identity_unrecoverable', $reminder->fresh()->last_error);
        $this->assertNull($reminder->fresh()->recipient_account_id);
    }

    public function test_mismatched_notification_type_is_not_accepted_as_a_successful_duplicate(): void
    {
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['08:10'], 'once_daily');
        app(DoseOccurrenceManager::class)->generate();
        $dose = DoseOccurrence::query()->orderBy('scheduled_at')->firstOrFail();
        $reminder = DoseReminder::query()->where('dose_occurrence_id', $dose->id)->where('reminder_type', 'BEFORE_DOSE')->firstOrFail();
        $eventKey = 'med-adherence:'.$dose->id.':BEFORE_DOSE';
        $reminder->forceFill(['status' => 'FAILED', 'attempts' => 1, 'next_attempt_at' => now('UTC'), 'recipient_account_id' => $actor->id])->save();
        InAppNotification::query()->create([
            'recipient_account_id' => $actor->id,
            'type' => InAppNotificationType::InvitationCreated->value,
            'event_key' => $eventKey,
            'payload' => [],
        ]);
        $this->useDatabaseNotificationWriter($actor);
        $patients = Mockery::mock(PatientAuthorizationProfileContract::class);
        $patients->shouldNotReceive('patientSummary');
        $this->app->instance(PatientAuthorizationProfileContract::class, $patients);

        app(DoseOccurrenceManager::class)->process();

        $this->assertSame('FAILED', $reminder->fresh()->status);
        $this->assertSame(2, (int) $reminder->fresh()->attempts);
        $this->assertSame(1, InAppNotification::query()->where('recipient_account_id', $actor->id)->where('event_key', $eventKey)->count());
    }

    public function test_mismatched_recipient_notification_is_not_accepted_instead_of_creating_exact_target(): void
    {
        [$actor, $patient] = $this->patient();
        [$otherRecipient] = $this->patient();
        $this->medication($actor, $patient, ['08:10'], 'once_daily');
        app(DoseOccurrenceManager::class)->generate();
        $dose = DoseOccurrence::query()->orderBy('scheduled_at')->firstOrFail();
        $reminder = DoseReminder::query()->where('dose_occurrence_id', $dose->id)->where('reminder_type', 'BEFORE_DOSE')->firstOrFail();
        $eventKey = 'med-adherence:'.$dose->id.':BEFORE_DOSE';
        $reminder->forceFill(['status' => 'FAILED', 'attempts' => 1, 'next_attempt_at' => now('UTC'), 'recipient_account_id' => $actor->id])->save();
        InAppNotification::query()->create([
            'recipient_account_id' => $otherRecipient->id,
            'type' => InAppNotificationType::MedicationBeforeDose->value,
            'event_key' => $eventKey,
            'payload' => [],
        ]);
        $this->useDatabaseNotificationWriter($actor);
        $patients = Mockery::mock(PatientAuthorizationProfileContract::class);
        $patients->shouldNotReceive('patientSummary');
        $this->app->instance(PatientAuthorizationProfileContract::class, $patients);

        app(DoseOccurrenceManager::class)->process();

        $this->assertSame('SENT', $reminder->fresh()->status);
        $this->assertDatabaseHas('in_app_notifications', ['recipient_account_id' => $actor->id, 'type' => InAppNotificationType::MedicationBeforeDose->value, 'event_key' => $eventKey]);
        $this->assertSame(1, InAppNotification::query()->where('recipient_account_id', $otherRecipient->id)->where('event_key', $eventKey)->count());
        $this->assertSame(1, InAppNotification::query()->where('recipient_account_id', $actor->id)->where('event_key', $eventKey)->count());
    }

    public function test_sent_reminder_is_not_dispatched_again(): void
    {
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['08:10'], 'once_daily');
        app(DoseOccurrenceManager::class)->generate();
        $dose = DoseOccurrence::query()->orderBy('scheduled_at')->firstOrFail();
        $reminder = DoseReminder::query()->where('dose_occurrence_id', $dose->id)->where('reminder_type', 'BEFORE_DOSE')->firstOrFail();
        $dispatcher = Mockery::mock(InAppNotificationDispatcher::class);
        $dispatcher->shouldReceive('dispatch')->once()
            ->with((int) $actor->id, InAppNotificationType::MedicationBeforeDose, 'med-adherence:'.$dose->id.':BEFORE_DOSE')
            ->andReturn(true);
        $this->app->instance(InAppNotificationDispatcher::class, $dispatcher);

        $manager = app(DoseOccurrenceManager::class);
        $manager->process();
        $manager->process();

        $this->assertSame('SENT', $reminder->fresh()->status);
        $this->assertSame(1, (int) $reminder->fresh()->attempts);
    }

    public function test_retry_keeps_original_recipient_after_owner_resolution_changes(): void
    {
        [$originalRecipient, $patient] = $this->patient();
        $newRecipient = User::factory()->create();
        $this->medication($originalRecipient, $patient, ['08:10'], 'once_daily');
        app(DoseOccurrenceManager::class)->generate();
        $dose = DoseOccurrence::query()->orderBy('scheduled_at')->firstOrFail();
        $reminder = DoseReminder::query()->where('dose_occurrence_id', $dose->id)->where('reminder_type', 'BEFORE_DOSE')->firstOrFail();
        $firstLookup = Mockery::mock(PatientAuthorizationProfileContract::class);
        $firstLookup->shouldReceive('patientSummary')->once()->with((int) $patient)->andReturn(new PatientNetworkSummary((int) $patient, (int) $originalRecipient->id, 'Patient'));
        $this->app->instance(PatientAuthorizationProfileContract::class, $firstLookup);
        $dispatcher = Mockery::mock(InAppNotificationDispatcher::class);
        $dispatcher->shouldReceive('dispatch')->twice()
            ->with((int) $originalRecipient->id, InAppNotificationType::MedicationBeforeDose, 'med-adherence:'.$dose->id.':BEFORE_DOSE')
            ->andReturn(false, true);
        $this->app->instance(InAppNotificationDispatcher::class, $dispatcher);

        $manager = app(DoseOccurrenceManager::class);
        $manager->process();
        $this->assertSame((int) $originalRecipient->id, (int) $reminder->fresh()->recipient_account_id);
        $this->travelTo($reminder->fresh()->next_attempt_at);
        $changedLookup = Mockery::mock(PatientAuthorizationProfileContract::class);
        $changedLookup->shouldNotReceive('patientSummary');
        $this->app->instance(PatientAuthorizationProfileContract::class, $changedLookup);
        $manager = app(DoseOccurrenceManager::class);
        $manager->process();

        $this->assertNotSame((int) $newRecipient->id, (int) $reminder->fresh()->recipient_account_id);
        $this->assertSame((int) $originalRecipient->id, (int) $reminder->fresh()->recipient_account_id);
        $this->assertSame('SENT', $reminder->fresh()->status);
        $this->assertSame(2, (int) $reminder->fresh()->attempts);
    }

    public function test_inactive_snapshotted_recipient_is_retried_without_redirection(): void
    {
        [$originalRecipient, $patient] = $this->patient();
        $newRecipient = User::factory()->create();
        $this->medication($originalRecipient, $patient, ['08:10'], 'once_daily');
        app(DoseOccurrenceManager::class)->generate();
        $dose = DoseOccurrence::query()->orderBy('scheduled_at')->firstOrFail();
        $reminder = DoseReminder::query()->where('dose_occurrence_id', $dose->id)->where('reminder_type', 'BEFORE_DOSE')->firstOrFail();
        $patients = Mockery::mock(PatientAuthorizationProfileContract::class);
        $patients->shouldReceive('patientSummary')->once()->andReturn(new PatientNetworkSummary((int) $patient, (int) $originalRecipient->id, 'Patient'));
        $this->app->instance(PatientAuthorizationProfileContract::class, $patients);
        $accounts = Mockery::mock(AccountDirectoryContract::class);
        $accounts->shouldReceive('isActiveAccountId')->twice()->with((int) $originalRecipient->id)->andReturn(false, false);
        $this->app->instance(AccountDirectoryContract::class, $accounts);
        $this->app->instance(InAppNotificationDispatcher::class, app(InAppNotificationWriter::class));

        $manager = app(DoseOccurrenceManager::class);
        $manager->process();
        $this->assertSame('FAILED', $reminder->fresh()->status);
        $this->assertSame((int) $originalRecipient->id, (int) $reminder->fresh()->recipient_account_id);
        DB::table('personal_profiles')->where('user_id', $originalRecipient->id)->update(['user_id' => $newRecipient->id]);
        $this->travelTo($reminder->fresh()->next_attempt_at);
        $manager = app(DoseOccurrenceManager::class);
        $manager->process();

        $this->assertSame('FAILED', $reminder->fresh()->status);
        $this->assertSame(2, (int) $reminder->fresh()->attempts);
        $this->assertSame((int) $originalRecipient->id, (int) $reminder->fresh()->recipient_account_id);
        $this->assertDatabaseCount('in_app_notifications', 0);
    }

    public function test_patient_can_record_skipped_dose_but_other_patient_cannot_access_it(): void
    {
        [$actor, $patient] = $this->patient();
        $other = $this->patient()[1];
        $this->medication($actor, $patient, ['12:00'], 'once_daily');
        $manager = app(DoseOccurrenceManager::class);
        $manager->generate();
        $dose = DoseOccurrence::query()->firstOrFail();

        $this->actingAs($actor);
        $this->postJson("/api/v1/patient-profiles/{$other}/adherence/doses/{$dose->id}/action", ['action' => 'SKIPPED'])->assertForbidden();
        $this->postJson("/api/v1/patient-profiles/{$patient}/adherence/doses/{$dose->id}/action", ['action' => 'SKIPPED', 'reason' => 'Optional'])->assertOk();
        $this->assertSame('SKIPPED', $dose->fresh()->status);
        $this->assertDatabaseHas('dose_adherence_events', ['dose_occurrence_id' => $dose->id, 'actor_user_id' => $actor->id, 'event_type' => 'SKIPPED']);
        $this->postJson("/api/v1/patient-profiles/{$patient}/adherence/doses/{$dose->id}/action", ['action' => 'TAKEN'])->assertUnprocessable();
    }

    public function test_expired_dose_becomes_missed_and_late_intake_preserves_both_events(): void
    {
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['08:00'], 'once_daily');
        $manager = app(DoseOccurrenceManager::class);
        $manager->generate();
        $dose = DoseOccurrence::query()->firstOrFail();

        $this->travelTo(CarbonImmutable::parse('2026-11-19 12:01:00', 'Asia/Riyadh'));
        $manager->process();
        $this->assertSame('MISSED', $dose->fresh()->status);
        $this->actingAs($actor);
        $this->postJson("/api/v1/patient-profiles/{$patient}/adherence/doses/{$dose->id}/action", ['action' => 'TAKEN'])->assertOk();
        $this->assertSame('TAKEN_LATE', $dose->fresh()->status);
        $this->assertSame(['DUE', 'MISSED', 'TAKEN_LATE'], DB::table('dose_adherence_events')->where('dose_occurrence_id', $dose->id)->orderBy('id')->pluck('event_type')->all());
    }

    public function test_occurrence_transition_rolls_back_when_event_append_fails(): void
    {
        [$actor, $patient] = $this->patient();
        $this->medication($actor, $patient, ['12:00'], 'once_daily');
        app(DoseOccurrenceManager::class)->generate();
        $dose = DoseOccurrence::query()->firstOrFail();
        $injectEventFailure = true;
        DB::listen(static function (QueryExecuted $query) use (&$injectEventFailure): void {
            if ($injectEventFailure && str_contains(strtolower($query->sql), 'dose_adherence_events')) {
                $injectEventFailure = false;
                throw new \RuntimeException('simulated event persistence failure');
            }
        });

        $access = Mockery::mock(PatientDataAccessContract::class);
        $access->shouldReceive('allowsPatientSelfAccess')->once()->with($actor, $patient)->andReturn(true);
        $this->app->instance(PatientDataAccessContract::class, $access);

        try {
            app(DoseOccurrenceManager::class)->act($actor, $patient, (int) $dose->id, 'SKIPPED');
            $this->fail('The failed event append did not abort the state transition.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('simulated event persistence failure', $exception->getMessage());
        } finally {
            $injectEventFailure = false;
        }
        $this->assertSame('SCHEDULED', $dose->fresh()->status);
        $this->assertDatabaseCount('dose_adherence_events', 0);
    }

    public function test_only_exact_adherence_caregiver_permission_is_accepted(): void
    {
        [$patientUser, $patient] = $this->patient();
        [$caregiver] = $this->caregiver();
        $relationship = CareRelationship::query()->create(['patient_profile_id' => $patient, 'caregiver_user_id' => $caregiver->id, 'status' => CareRelationshipStatus::Active->value, 'activated_at' => now()]);
        CareRelationshipPermission::query()->create(['care_relationship_id' => $relationship->id, 'permission_group' => PermissionGroup::MedicationsManage->value]);
        $this->medication($patientUser, $patient, ['12:00'], 'once_daily');
        app(DoseOccurrenceManager::class)->generate();
        $this->actingAs($caregiver);
        $this->getJson("/api/v1/patient-profiles/{$patient}/adherence/doses")->assertForbidden();
        CareRelationshipPermission::query()->create(['care_relationship_id' => $relationship->id, 'permission_group' => PermissionGroup::MedicationAdherenceManage->value]);
        $this->getJson("/api/v1/patient-profiles/{$patient}/adherence/doses")->assertOk();
    }

    private function patient(): array
    {
        $user = User::factory()->create();
        $profile = PersonalProfile::query()->create(['user_id' => $user->id, 'full_name' => 'Adherence Patient', 'date_of_birth' => '1950-01-01', 'gender' => 'female', 'profile_completion_status' => 'complete']);
        $patient = PatientProfile::query()->create(['personal_profile_id' => $profile->id, 'patient_number' => 'AD'.Str::upper(Str::random(8)), 'created_by_user_id' => $user->id]);

        return [$user, (int) $patient->id];
    }

    private function useDatabaseNotificationWriter(User $recipient): void
    {
        $accounts = Mockery::mock(AccountDirectoryContract::class);
        $accounts->shouldReceive('isActiveAccountId')->with((int) $recipient->id)->andReturn(true);
        $this->app->instance(AccountDirectoryContract::class, $accounts);
        $this->app->instance(InAppNotificationDispatcher::class, app(InAppNotificationWriter::class));
    }

    private function caregiver(): array
    {
        $user = User::factory()->create();
        $profile = PersonalProfile::query()->create(['user_id' => $user->id, 'full_name' => 'Adherence Caregiver', 'date_of_birth' => '1980-01-01', 'gender' => 'female', 'profile_completion_status' => 'incomplete']);
        app(InitialRoleSelectionContract::class)->replaceForProfile((int) $profile->id, ['caregiver']);
        DB::table('caregiver_profiles')->insert(['personal_profile_id' => $profile->id, 'created_at' => now(), 'updated_at' => now()]);
        $profile->forceFill(['profile_completion_status' => 'complete', 'role_selection_locked_at' => now()])->save();

        return [$user];
    }

    private function medication(User $actor, int $patient, array $times, string $frequency, string $timezone = 'Asia/Riyadh'): PatientMedication
    {
        $med = PatientMedication::query()->forceCreate(['patient_id' => $patient, 'medication_name' => 'Test medicine', 'strength' => '10 mg', 'dosage_value' => '1.0000', 'dosage_unit' => 'tablet', 'route' => 'oral', 'start_date' => '2026-11-19', 'end_date' => null, 'prescription_source' => 'physician', 'prescription_source_details' => null, 'instructions' => 'private', 'status' => 'ACTIVE', 'created_by' => $actor->id]);
        MedicationSchedule::query()->forceCreate(['patient_medication_id' => $med->id, 'frequency_type' => $frequency, 'frequency_interval' => null, 'scheduled_times' => $times, 'scheduled_days' => [], 'timezone' => $timezone, 'effective_start_date' => '2026-11-19', 'effective_end_date' => null]);

        return $med;
    }
}
