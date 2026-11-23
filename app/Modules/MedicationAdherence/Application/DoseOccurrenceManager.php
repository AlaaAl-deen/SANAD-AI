<?php

namespace App\Modules\MedicationAdherence\Application;

use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditCategory;
use App\Modules\Audit\Data\AuditEvent;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\MedicationAdherence\Models\DoseAdherenceEvent;
use App\Modules\MedicationAdherence\Models\DoseOccurrence;
use App\Modules\MedicationAdherence\Models\DoseReminder;
use App\Modules\MedicationManagement\Contracts\MedicationScheduleReadContract;
use App\Modules\MedicationManagement\Data\MedicationScheduleSnapshot;
use App\Modules\Notifications\Contracts\InAppNotificationDispatcher;
use App\Modules\Notifications\Contracts\NotificationRecipientRecoveryContract;
use App\Modules\Notifications\Domain\InAppNotificationType;
use App\Modules\Notifications\Domain\NotificationRecipientRecoveryStatus;
use App\Modules\UserManagement\Contracts\PatientAuthorizationProfileContract;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

final class DoseOccurrenceManager
{
    private const MAX_REMINDER_ATTEMPTS = 10;
    private const DEFAULT_RETRY_DELAYS_MINUTES = [1, 5, 15, 30, 60];

    public function __construct(
        private readonly MedicationScheduleReadContract $schedules,
        private readonly PatientDataAccessContract $access,
        private readonly AuditRecorder $audit,
        private readonly PatientAuthorizationProfileContract $patients,
        private readonly InAppNotificationDispatcher $notifications,
        private readonly NotificationRecipientRecoveryContract $recipientRecovery,
    ) {}

    public function generate(): int
    {
        $created = 0;
        $afterId = 0;
        $startUtc = CarbonImmutable::now('UTC')->startOfMinute();
        $endUtc = $startUtc->addDays(7)->subSecond();
        do {
            $batch = $this->schedules->activeSchedulesForGeneration($afterId, 250);
            foreach ($batch as $schedule) {
                $afterId = max($afterId, $schedule->medicationId);
                $created += $this->generateForSchedule($schedule, $startUtc, $endUtc);
            }
        } while (count($batch) === 250);

        return $created;
    }

    private function generateForSchedule(MedicationScheduleSnapshot $s, CarbonImmutable $from, CarbonImmutable $through): int
    {
        if ($s->medicationStatus !== 'ACTIVE' || $s->scheduleId < 1 || $s->medicationStartDate === null) {
            return 0;
        }
        $timezone = (string) config('medication_adherence.timezone');
        $zone = new DateTimeZone($timezone);
        $localFrom = $from->setTimezone($zone)->startOfDay();
        $localThrough = $through->setTimezone($zone)->endOfDay();
        $start = CarbonImmutable::parse($s->effectiveStartDate, $zone)->max(CarbonImmutable::parse($s->medicationStartDate, $zone))->startOfDay();
        $end = $localThrough;
        foreach ([$s->effectiveEndDate, $s->medicationEndDate] as $limit) {
            if ($limit !== null) {
                $end = $end->min(CarbonImmutable::parse($limit, $zone)->endOfDay());
            }
        }
        $start = $start->max($localFrom);
        if ($end->lt($start)) {
            return 0;
        }
        $created = 0;
        if ($s->frequencyType === 'every_n_hours' && $s->frequencyInterval !== null) {
            $anchorDate = CarbonImmutable::parse($s->effectiveStartDate, $zone)->max(CarbonImmutable::parse($s->medicationStartDate, $zone))->startOfDay();
            $anchor = CarbonImmutable::parse($anchorDate->toDateString().' '.($s->scheduledTimes[0] ?? '00:00'), $zone)->setTimezone('UTC');
            $limit = $through->setTimezone('UTC');
            $hours = max(1, $s->frequencyInterval);
            for ($at = $anchor; $at->lte($limit); $at = $at->addHours($hours)) {
                $local = $at->setTimezone($zone);
                if ($local->lt($start) || $local->gt($end) || $at->lt($from)) {
                    continue;
                }
                $created += $this->insertOccurrence($s, $at, $timezone);
            }

            return $created;
        }
        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            if ($s->scheduledDays !== [] && ! in_array(strtolower($day->format('D')), $s->scheduledDays, true)) {
                continue;
            }
            foreach ($s->scheduledTimes as $time) {
                try {
                    $at = CarbonImmutable::parse($day->toDateString().' '.$time, $zone);
                } catch (Throwable) {
                    continue;
                }
                if ($at->format('Y-m-d H:i') !== $day->toDateString().' '.$time) {
                    continue;
                }
                if ($at->lt($from) || $at->gt($through)) {
                    continue;
                }
                $created += $this->insertOccurrence($s, $at->setTimezone('UTC'), $timezone);
            }
        }

        return $created;
    }

    private function insertOccurrence(MedicationScheduleSnapshot $s, CarbonImmutable $at, string $zone): int
    {
        return DB::transaction(function () use ($s, $at, $zone): int {
            $now = now('UTC');
            $id = DB::table('dose_occurrences')->insertOrIgnore([
                'medication_id' => $s->medicationId, 'medication_schedule_id' => $s->scheduleId,
                'patient_profile_id' => $s->patientProfileId, 'scheduled_at' => $at->format('Y-m-d H:i:s'),
                'timezone' => $zone, 'grace_period_minutes' => (int) config('medication_adherence.grace_period_minutes', 120),
                'medication_name_snapshot' => $s->medicationName,
                'medication_strength_snapshot' => $s->strength,
                'dosage_value_snapshot' => $s->dosageValue,
                'dosage_unit_snapshot' => $s->dosageUnit,
                'route_snapshot' => $s->route,
                'status' => 'SCHEDULED', 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($id !== 1) {
                return 0;
            }
            $occurrence = DoseOccurrence::query()->where('medication_schedule_id', $s->scheduleId)->where('scheduled_at', $at->format('Y-m-d H:i:s'))->firstOrFail();
            foreach ([['BEFORE_DOSE', $at->subMinutes(10)], ['DOSE_DUE', $at], ['DOSE_MISSED', $at->addMinutes((int) config('medication_adherence.grace_period_minutes', 120))]] as [$type, $when]) {
                DoseReminder::query()->create([
                    'dose_occurrence_id' => $occurrence->id,
                    'reminder_type' => $type,
                    'scheduled_for' => $when->format('Y-m-d H:i:s'),
                    'status' => 'PENDING',
                    'recipient_snapshot_state' => 'UNRESOLVED',
                ]);
            }

            return 1;
        });
    }

    public function list(Authenticatable $actor, int $patientId, int $perPage = 20)
    {
        $this->authorize($actor, $patientId);

        return DoseOccurrence::query()->where('patient_profile_id', $patientId)->with('events')->orderByDesc('scheduled_at')->paginate(min(100, max(1, $perPage)));
    }

    /**
     * @return array{today: LengthAwarePaginator, upcoming: LengthAwarePaginator, history: LengthAwarePaginator}
     */
    public function listSections(Authenticatable $actor, int $patientId, int $perPage = 20): array
    {
        $this->authorize($actor, $patientId);

        $perPage = min(100, max(1, $perPage));
        $now = CarbonImmutable::now('UTC');
        $zone = new DateTimeZone((string) config('medication_adherence.timezone'));
        $tomorrowUtc = $now->setTimezone($zone)->addDay()->startOfDay()->setTimezone('UTC');
        $base = DoseOccurrence::query()->where('patient_profile_id', $patientId)->with('events');

        return [
            'today' => (clone $base)->where('scheduled_at', '>=', $now)->where('scheduled_at', '<', $tomorrowUtc)
                ->orderBy('scheduled_at')->paginate($perPage, ['*'], 'today_page'),
            'upcoming' => (clone $base)->where('scheduled_at', '>=', $tomorrowUtc)
                ->orderBy('scheduled_at')->paginate($perPage, ['*'], 'upcoming_page'),
            'history' => (clone $base)->where('scheduled_at', '<', $now)
                ->orderByDesc('scheduled_at')->paginate($perPage, ['*'], 'history_page'),
        ];
    }

    public function act(Authenticatable $actor, int $patientId, int $occurrenceId, string $action, ?string $reason = null, ?string $actualAt = null): DoseOccurrence
    {
        $this->authorize($actor, $patientId);
        if (! in_array($action, ['TAKEN', 'SKIPPED'], true)) {
            throw ValidationException::withMessages(['action' => 'Invalid adherence action.']);
        }
        if ($reason !== null && mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Reason is too long.']);
        }
        $recorded = CarbonImmutable::now('UTC');
        $actual = $actualAt === null ? $recorded : $this->parseActualIntakeAt($actualAt);
        if ($actual->gt($recorded)) {
            throw ValidationException::withMessages(['actual_intake_at' => 'The intake time cannot be in the future.']);
        }
        $eventType = '';
        $dose = DB::transaction(function () use ($patientId, $occurrenceId, $actor, $action, $reason, $actual, $recorded, &$eventType): DoseOccurrence {
            $dose = DoseOccurrence::query()->where('patient_profile_id', $patientId)->whereKey($occurrenceId)->lockForUpdate()->firstOrFail();
            $scheduledAtUtc = $dose->scheduled_at->setTimezone('UTC');
            if (! in_array($dose->status, ['SCHEDULED', 'DUE', 'MISSED'], true)) {
                throw ValidationException::withMessages(['status' => 'This dose already has a recorded outcome.']);
            }
            if ($action === 'SKIPPED' && $dose->status === 'MISSED') {
                throw ValidationException::withMessages(['status' => 'A missed dose cannot be changed to skipped.']);
            }
            if ($action === 'SKIPPED' && $recorded->gte($scheduledAtUtc->addMinutes($dose->grace_period_minutes))) {
                throw ValidationException::withMessages(['status' => 'The grace period has elapsed; this dose is no longer eligible to be skipped.']);
            }
            if ($dose->status === 'MISSED' && $action !== 'TAKEN') {
                throw ValidationException::withMessages(['status' => 'Invalid transition.']);
            }
            if ($action === 'TAKEN') {
                $late = $dose->status === 'MISSED' || $recorded->gte($scheduledAtUtc->addMinutes($dose->grace_period_minutes));
                if ($late && $dose->status !== 'MISSED') {
                    $dose->status = 'MISSED';
                    $dose->missed_at = $recorded;
                    $dose->save();
                    $this->event($dose, null, 'SYSTEM', 'MISSED', $recorded, null, null);
                }
                $dose->status = $late ? 'TAKEN_LATE' : 'TAKEN';
                $dose->actual_intake_at = $actual;
                $dose->taken_recorded_at = $recorded;
                $dose->save();
                $eventType = $late ? 'TAKEN_LATE' : 'TAKEN';
            } else {
                $dose->status = 'SKIPPED';
                $dose->skipped_at = $recorded;
                $dose->save();
                $eventType = 'SKIPPED';
            }
            $this->event($dose, (int) $actor->getAuthIdentifier(), 'USER', $eventType, $recorded, $action === 'TAKEN' ? $actual : null, $reason);

            return $dose->fresh();
        });
        try {
            $this->audit->record(new AuditEvent('medicationadherence.dose.'.strtolower($eventType), AuditCategory::Medical, AuditEvent::ACTOR_USER, (int) $actor->getAuthIdentifier(), 'dose_occurrence', $dose->id, $recorded, metadata: ['patient_profile_id' => $patientId]));
        } catch (Throwable) {
        }

        return $dose;
    }

    private function event(DoseOccurrence $dose, ?int $actorId, string $actorType, string $type, CarbonImmutable $at, ?CarbonImmutable $actual, ?string $reason): void
    {
        DoseAdherenceEvent::query()->create(['dose_occurrence_id' => $dose->id, 'patient_profile_id' => $dose->patient_profile_id, 'actor_user_id' => $actorId, 'actor_type' => $actorType, 'event_type' => $type, 'recorded_at' => $at, 'actual_intake_at' => $actual, 'reason' => $reason]);
    }

    private function parseActualIntakeAt(string $value): CarbonImmutable
    {
        $value = trim($value);
        $format = '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:?\d{2})?$/i';
        $dateParts = date_parse($value);
        if (! preg_match($format, $value)
            || ($dateParts['error_count'] ?? 1) > 0
            || ($dateParts['warning_count'] ?? 1) > 0) {
            throw ValidationException::withMessages(['actual_intake_at' => 'Enter a valid local or offset-aware date and time.']);
        }

        try {
            return CarbonImmutable::parse($value, (string) config('medication_adherence.timezone'))->setTimezone('UTC');
        } catch (Throwable) {
            throw ValidationException::withMessages(['actual_intake_at' => 'Enter a valid local or offset-aware date and time.']);
        }
    }

    private function authorize(Authenticatable $actor, int $patientId): void
    {
        try {
            $ok = $this->access->allowsPatientSelfAccess($actor, $patientId) || $this->access->allowsCaregiverPermission($actor, $patientId, PermissionGroup::MedicationAdherenceManage);
        } catch (Throwable) {
            $ok = false;
        }
        if (! $ok) {
            throw new AuthorizationException('You are not authorized to access adherence for this patient.');
        }
    }

    /** Process reminders only from a top-level invocation, so recipient snapshots commit before dispatch. */
    public function process(): void
    {
        if (DB::connection()->transactionLevel() > 0) {
            throw new \LogicException('Medication adherence processing must not run inside an existing database transaction.');
        }

        $now = CarbonImmutable::now('UTC');
        DoseOccurrence::query()->whereIn('status', ['SCHEDULED', 'DUE'])->where('scheduled_at', '<=', $now)->orderBy('id')->chunkById(200, function ($rows) use ($now): void {
            foreach ($rows as $row) {
                DB::transaction(function () use ($row, $now): void {
                    $dose = DoseOccurrence::query()->whereKey($row->id)->lockForUpdate()->first();
                    if ($dose === null || ! in_array($dose->status, ['SCHEDULED', 'DUE'], true)) {
                        return;
                    }
                    $scheduledAtUtc = $dose->scheduled_at->setTimezone('UTC');
                    if ($scheduledAtUtc->gt($now)) {
                        return;
                    }
                    if ($dose->status === 'SCHEDULED') {
                        $dose->status = 'DUE';
                        $dose->save();
                        $this->event($dose, null, 'SYSTEM', 'DUE', $now, null, null);
                    }
                    if ($scheduledAtUtc->addMinutes($dose->grace_period_minutes)->lte($now)) {
                        $dose->status = 'MISSED';
                        $dose->missed_at = $now;
                        $dose->save();
                        $this->event($dose, null, 'SYSTEM', 'MISSED', $now, null, null);
                    }
                });
            }
        });
        $maxAttempts = $this->maxReminderAttempts();
        DoseReminder::query()->where('attempts', '<', $maxAttempts)->where('scheduled_for', '<=', $now)
            ->where(static function ($query) use ($now): void {
                $query->where(static fn ($pending) => $pending->where('status', 'PENDING'))
                    ->orWhere(static fn ($failed) => $failed->where('status', 'FAILED')->whereNotNull('next_attempt_at')->where('next_attempt_at', '<=', $now));
            })->orderBy('id')->chunkById(200, function ($reminders) use ($now, $maxAttempts): void {
            foreach ($reminders as $reminder) {
                try {
                    $this->deliverReminder((int) $reminder->id, $maxAttempts);
                } catch (Throwable) {
                    // A single reminder failure must not stop the rest of this batch.
                }
            }
        });
    }

    private function deliverReminder(int $id, int $maxAttempts): void
    {
        if (! $this->persistRecipientSnapshot($id, $maxAttempts)) {
            return;
        }

        DB::transaction(function () use ($id, $maxAttempts): void {
            $reminder = DoseReminder::query()->whereKey($id)->lockForUpdate()->first();
            $now = CarbonImmutable::now('UTC');
            if ($reminder === null || ! $this->reminderIsEligible($reminder, $now, $maxAttempts)
                || $reminder->recipient_account_id === null) {
                return;
            }
            $dose = DoseOccurrence::query()->whereKey($reminder->dose_occurrence_id)->lockForUpdate()->first();
            if ($dose === null || ! $this->isReminderRelevant($reminder, $dose)) {
                $this->suppressReminder($reminder, 'dose_not_relevant');

                return;
            }

            $type = $this->notificationType($reminder);
            try {
                $sent = $this->notifications->dispatch((int) $reminder->recipient_account_id, $type, $this->eventKey($dose, $reminder));
                $reminder->attempts++;
                $observedAt = CarbonImmutable::now('UTC');
                $reminder->status = $sent ? 'SENT' : ($reminder->attempts >= $maxAttempts ? 'EXHAUSTED' : 'FAILED');
                $reminder->sent_at = $sent ? $observedAt : null;
                $reminder->last_error = $sent ? null : 'delivery_not_confirmed';
                $reminder->next_attempt_at = $sent ? null : $this->nextRetryAt($reminder->attempts, $observedAt, $maxAttempts);
            } catch (Throwable) {
                $this->recordReminderFailure($reminder, 'delivery_failed', $maxAttempts, CarbonImmutable::now('UTC'));
            }
            $reminder->save();
        });
    }

    /** Persist the recipient in its own committed transaction before dispatch begins. */
    private function persistRecipientSnapshot(int $id, int $maxAttempts): bool
    {
        return DB::transaction(function () use ($id, $maxAttempts): bool {
            $reminder = DoseReminder::query()->whereKey($id)->lockForUpdate()->first();
            $now = CarbonImmutable::now('UTC');
            if ($reminder === null || ! $this->reminderIsEligible($reminder, $now, $maxAttempts)) {
                return false;
            }

            $dose = DoseOccurrence::query()->whereKey($reminder->dose_occurrence_id)->lockForUpdate()->first();
            if ($dose === null || ! $this->isReminderRelevant($reminder, $dose)) {
                $this->suppressReminder($reminder, 'dose_not_relevant');

                return false;
            }
            if ($reminder->recipient_snapshot_state === 'SNAPSHOTTED' && $reminder->recipient_account_id === null) {
                $this->suppressReminder($reminder, 'recipient_snapshot_inconsistent');

                return false;
            }
            if ($reminder->recipient_account_id !== null) {
                if ($reminder->recipient_snapshot_state !== 'SNAPSHOTTED') {
                    $reminder->recipient_snapshot_state = 'SNAPSHOTTED';
                    $reminder->save();
                }

                return true;
            }

            $type = $this->notificationType($reminder);
            $eventKey = $this->eventKey($dose, $reminder);
            try {
                $recovery = $this->recipientRecovery->recoverUnambiguousRecipient($eventKey, $type);
            } catch (Throwable) {
                $this->recordReminderFailure($reminder, 'recipient_recovery_failed', $maxAttempts, CarbonImmutable::now('UTC'));
                $reminder->save();

                return false;
            }

            if ($recovery->status === NotificationRecipientRecoveryStatus::Matched && $recovery->recipientAccountId !== null) {
                $reminder->recipient_account_id = $recovery->recipientAccountId;
                $reminder->recipient_snapshot_state = 'SNAPSHOTTED';
                $reminder->save();

                return true;
            }
            if ($recovery->status !== NotificationRecipientRecoveryStatus::NotFound
                || $reminder->recipient_snapshot_state === 'LEGACY_UNKNOWN') {
                $error = $recovery->status === NotificationRecipientRecoveryStatus::Ambiguous
                    ? 'recipient_identity_ambiguous'
                    : ($recovery->status === NotificationRecipientRecoveryStatus::TypeMismatch
                        ? 'recipient_identity_mismatch'
                        : 'recipient_identity_unrecoverable');
                $this->suppressReminder($reminder, $error);

                return false;
            }

            try {
                $summary = $this->patients->patientSummary((int) $dose->patient_profile_id);
            } catch (Throwable) {
                $this->recordReminderFailure($reminder, 'recipient_lookup_failed', $maxAttempts, CarbonImmutable::now('UTC'));
                $reminder->save();

                return false;
            }
            if ($summary?->accountOwnerId === null) {
                $this->recordReminderFailure($reminder, 'recipient_unavailable', $maxAttempts, CarbonImmutable::now('UTC'));
                $reminder->save();

                return false;
            }

            $reminder->recipient_account_id = $summary->accountOwnerId;
            $reminder->recipient_snapshot_state = 'SNAPSHOTTED';
            $reminder->save();

            return true;
        });
    }

    private function reminderIsEligible(DoseReminder $reminder, CarbonImmutable $now, int $maxAttempts): bool
    {
        if ($reminder->attempts >= $maxAttempts || $reminder->scheduled_for->gt($now)) {
            return false;
        }

        return $reminder->status === 'PENDING'
            || ($reminder->status === 'FAILED' && $reminder->next_attempt_at !== null && $reminder->next_attempt_at->lte($now));
    }

    private function isReminderRelevant(DoseReminder $reminder, DoseOccurrence $dose): bool
    {
        return match ($reminder->reminder_type) {
            'BEFORE_DOSE' => $dose->status === 'SCHEDULED',
            'DOSE_DUE' => $dose->status === 'DUE',
            'DOSE_MISSED' => $dose->status === 'MISSED',
            default => false,
        } && ! in_array($dose->status, ['TAKEN', 'TAKEN_LATE', 'SKIPPED'], true);
    }

    private function suppressReminder(DoseReminder $reminder, string $reason): void
    {
        $reminder->status = 'SUPPRESSED';
        $reminder->next_attempt_at = null;
        $reminder->last_error = $reason;
        $reminder->save();
    }

    private function notificationType(DoseReminder $reminder): InAppNotificationType
    {
        return match ($reminder->reminder_type) {
            'BEFORE_DOSE' => InAppNotificationType::MedicationBeforeDose,
            'DOSE_DUE' => InAppNotificationType::MedicationDoseDue,
            default => InAppNotificationType::MedicationDoseMissed,
        };
    }

    private function eventKey(DoseOccurrence $dose, DoseReminder $reminder): string
    {
        return 'med-adherence:'.$dose->id.':'.$reminder->reminder_type;
    }

    private function recordReminderFailure(DoseReminder $reminder, string $code, int $maxAttempts, CarbonImmutable $failedAt): void
    {
        $reminder->attempts++;
        $reminder->status = $reminder->attempts >= $maxAttempts ? 'EXHAUSTED' : 'FAILED';
        $reminder->last_error = $code;
        $reminder->next_attempt_at = $this->nextRetryAt($reminder->attempts, $failedAt, $maxAttempts);
    }

    private function maxReminderAttempts(): int
    {
        $configured = config('medication_adherence.reminder_max_attempts', self::MAX_REMINDER_ATTEMPTS);

        return is_numeric($configured) && (int) $configured >= 1 && (int) $configured <= self::MAX_REMINDER_ATTEMPTS
            ? (int) $configured
            : self::MAX_REMINDER_ATTEMPTS;
    }

    private function nextRetryAt(int $attempts, CarbonImmutable $failedAt, int $maxAttempts): ?CarbonImmutable
    {
        if ($attempts >= $maxAttempts) {
            return null;
        }
        $policy = config('medication_adherence.reminder_retry_delays');
        $delays = is_array($policy) && ($policy['unit'] ?? null) === 'minutes' && is_array($policy['delays'] ?? null)
            ? $policy['delays']
            : self::DEFAULT_RETRY_DELAYS_MINUTES;
        if (! array_is_list($delays) || $delays === []
            || count(array_filter($delays, static fn ($delay): bool => is_int($delay) && $delay > 0 && $delay <= 525600)) !== count($delays)) {
            $delays = self::DEFAULT_RETRY_DELAYS_MINUTES;
        }
        $index = min(max(0, $attempts - 1), count($delays) - 1);

        return $failedAt->addMinutes($delays[$index]);
    }
}
