<?php

namespace App\Modules\MedicationManagement\Application;

use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditCategory;
use App\Modules\Audit\Data\AuditEvent;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\MedicationManagement\Models\MedicationChangeHistory;
use App\Modules\MedicationManagement\Models\PatientMedication;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class MedicationManager
{
    private const MEDICATION_FIELDS = [
        'medication_name', 'strength', 'dosage_value', 'dosage_unit', 'route',
        'start_date', 'end_date', 'prescription_source', 'prescription_source_details', 'instructions',
    ];

    public function __construct(private readonly PatientDataAccessContract $access, private readonly AuditRecorder $audit) {}

    public function canView(Authenticatable $actor, int $patientId): bool
    {
        try {
            return $this->access->allowsPatientSelfAccess($actor, $patientId)
                || $this->access->allowsCaregiverPermission($actor, $patientId, PermissionGroup::MedicationsManage);
        } catch (Throwable) {
            return false;
        }
    }

    public function canManage(Authenticatable $actor, int $patientId): bool
    {
        try {
            return $this->access->allowsCaregiverPermission($actor, $patientId, PermissionGroup::MedicationsManage);
        } catch (Throwable) {
            return false;
        }
    }

    public function authorizeView(Authenticatable $actor, int $patientId): void
    {
        if (! $this->canView($actor, $patientId)) {
            throw new AuthorizationException('You are not authorized to view this patient medication data.');
        }
    }

    public function list(Authenticatable $actor, int $patientId, bool $history = false)
    {
        $this->authorizeView($actor, $patientId);
        $statuses = $history ? ['COMPLETED', 'DISCONTINUED'] : ['ACTIVE', 'ON_HOLD'];

        return PatientMedication::query()->where('patient_id', $patientId)->whereIn('status', $statuses)
            ->with('schedule')->orderByDesc('updated_at')->orderByDesc('id')->paginate(20);
    }

    public function find(Authenticatable $actor, int $patientId, int $medicationId): PatientMedication
    {
        $this->authorizeView($actor, $patientId);

        return PatientMedication::query()->where('patient_id', $patientId)->with('schedule')->findOrFail($medicationId);
    }

    public function create(Authenticatable $actor, int $patientId, array $medication, array $schedule, ?string $reason = null): PatientMedication
    {
        $this->authorizeManage($actor, $patientId);
        $schedule = MedicationScheduleRules::validate($schedule);
        $this->assertTreatmentDates($medication);
        $this->assertScheduleWithinTreatment($medication, $schedule);

        $record = DB::transaction(function () use ($actor, $patientId, $medication, $schedule, $reason): PatientMedication {
            $record = new PatientMedication;
            $record->fill(array_intersect_key($medication, array_flip(self::MEDICATION_FIELDS)));
            $record->forceFill(['patient_id' => $patientId, 'created_by' => (int) $actor->getAuthIdentifier(), 'status' => 'ACTIVE'])->save();
            $record->schedule()->create($schedule);
            $this->appendHistory($record, $actor, 'created', null, $this->snapshot($record->fresh('schedule')), $reason);

            return $record->fresh('schedule');
        });

        $this->audit('medication.created', $actor, $patientId, (int) $record->id);

        return $record;
    }

    public function update(Authenticatable $actor, int $patientId, int $medicationId, array $data, ?string $reason = null): PatientMedication
    {
        $this->authorizeManage($actor, $patientId);
        $updated = DB::transaction(function () use ($actor, $patientId, $medicationId, $data, $reason): PatientMedication {
            $record = $this->lockMedication($patientId, $medicationId);
            $this->assertEditable($record);
            $changes = array_intersect_key($data, array_flip(self::MEDICATION_FIELDS));
            $treatment = array_merge([
                'start_date' => $record->start_date?->toDateString(),
                'end_date' => $record->end_date?->toDateString(),
            ], $changes);
            $this->assertTreatmentDates($treatment);
            if ($record->schedule !== null) {
                $this->assertScheduleWithinTreatment($treatment, $record->schedule->only([
                    'effective_start_date', 'effective_end_date',
                ]));
            }
            if (array_key_exists('start_date', $changes) && $record->schedule !== null
                && $this->dateString($changes['start_date']) > $record->schedule->effective_start_date->toDateString()) {
                throw ValidationException::withMessages(['start_date' => 'The start date cannot move after the current schedule effective date.']);
            }
            if (array_key_exists('end_date', $changes) && $changes['end_date'] !== null
                && $record->schedule?->effective_end_date !== null
                && $this->dateString($changes['end_date']) < $record->schedule->effective_end_date->toDateString()) {
                throw ValidationException::withMessages(['end_date' => 'The treatment end date cannot precede the schedule end date.']);
            }
            $previous = $this->changedValues($record, $changes);
            if ($previous === []) {
                throw ValidationException::withMessages(['medication' => 'No medication changes were provided.']);
            }
            $next = array_intersect_key($changes, $previous);
            $record->fill($next)->save();
            $this->appendHistory($record, $actor, 'updated', $previous, $next, $reason);

            return $record->fresh('schedule');
        });
        $this->audit('medication.updated', $actor, $patientId, $medicationId);

        return $updated;
    }

    public function updateSchedule(Authenticatable $actor, int $patientId, int $medicationId, array $scheduleData, ?string $reason = null): PatientMedication
    {
        $this->authorizeManage($actor, $patientId);
        $scheduleData = MedicationScheduleRules::validate($scheduleData);
        $updated = DB::transaction(function () use ($actor, $patientId, $medicationId, $scheduleData, $reason): PatientMedication {
            $record = $this->lockMedication($patientId, $medicationId);
            $this->assertEditable($record);
            $this->assertScheduleWithinTreatment($record->only(['start_date', 'end_date']), $scheduleData);
            $schedule = $record->schedule()->lockForUpdate()->firstOrFail();
            $fields = ['frequency_type', 'frequency_interval', 'scheduled_times', 'scheduled_days', 'timezone', 'effective_start_date', 'effective_end_date'];
            $beforeRaw = $schedule->only($fields);
            $afterRaw = array_intersect_key($scheduleData, array_flip($fields));
            $previous = $this->changedScheduleValues($beforeRaw, $afterRaw);
            if ($previous === []) {
                throw ValidationException::withMessages(['schedule' => 'No schedule changes were provided.']);
            }
            $next = array_intersect_key($afterRaw, $previous);
            $schedule->fill($next)->save();
            $this->appendHistory($record, $actor, 'schedule_updated', $previous, $next, $reason);

            return $record->fresh('schedule');
        });
        $this->audit('medication.schedule.updated', $actor, $patientId, $medicationId);

        return $updated;
    }

    public function transition(Authenticatable $actor, int $patientId, int $medicationId, string $target, ?string $reason = null): PatientMedication
    {
        $this->authorizeManage($actor, $patientId);
        [$updated, $from] = DB::transaction(function () use ($actor, $patientId, $medicationId, $target, $reason): array {
            $record = $this->lockMedication($patientId, $medicationId);
            $allowed = match ($record->status) {
                'ACTIVE' => ['COMPLETED', 'DISCONTINUED', 'ON_HOLD'],
                'ON_HOLD' => ['ACTIVE', 'COMPLETED', 'DISCONTINUED'],
                default => [],
            };
            if (! in_array($target, $allowed, true)) {
                throw ValidationException::withMessages(['status' => 'This medication status transition is not allowed.']);
            }
            $previous = ['status' => $record->status];
            $record->forceFill(['status' => $target])->save();
            $this->appendHistory($record, $actor, strtolower($target), $previous, ['status' => $target], $reason);

            return [$record->fresh('schedule'), $previous['status']];
        });
        $event = match ($target) {
            'COMPLETED' => 'medication.completed',
            'DISCONTINUED' => 'medication.discontinued',
            'ON_HOLD' => 'medication.placed_on_hold',
            'ACTIVE' => 'medication.resumed',
        };
        $this->audit($event, $actor, $patientId, $medicationId, $from, $target);

        return $updated;
    }

    public function changeHistory(Authenticatable $actor, int $patientId, int $medicationId)
    {
        $this->find($actor, $patientId, $medicationId);

        return MedicationChangeHistory::query()->where('patient_medication_id', $medicationId)
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(20);
    }

    private function authorizeManage(Authenticatable $actor, int $patientId): void
    {
        if (! $this->canManage($actor, $patientId)) {
            throw new AuthorizationException('You are not authorized to manage medications for this patient.');
        }
    }

    private function lockMedication(int $patientId, int $medicationId): PatientMedication
    {
        return PatientMedication::query()->where('patient_id', $patientId)->whereKey($medicationId)
            ->with('schedule')->lockForUpdate()->firstOrFail();
    }

    private function assertEditable(PatientMedication $record): void
    {
        if (in_array($record->status, ['DISCONTINUED', 'COMPLETED'], true)) {
            throw ValidationException::withMessages(['medication' => 'A completed or discontinued record cannot be edited. Create a new record for resumed treatment.']);
        }
    }

    private function assertScheduleWithinTreatment(array $medication, array $schedule): void
    {
        $treatmentStart = $this->dateString($medication['start_date']);
        $treatmentEnd = $medication['end_date'] ?? null;
        if ($treatmentEnd !== null) {
            $treatmentEnd = $this->dateString($treatmentEnd);
        }
        $scheduleStart = $this->dateString($schedule['effective_start_date']);
        $scheduleEnd = ($schedule['effective_end_date'] ?? null) === null
            ? null
            : $this->dateString($schedule['effective_end_date']);
        if ($scheduleStart < $treatmentStart) {
            throw ValidationException::withMessages(['schedule.effective_start_date' => 'The schedule cannot begin before treatment starts.']);
        }
        if ($treatmentEnd !== null && $scheduleStart > $treatmentEnd) {
            throw ValidationException::withMessages(['schedule.effective_start_date' => 'The schedule cannot begin after treatment ends.']);
        }
        if ($treatmentEnd !== null && $scheduleEnd !== null && $scheduleEnd > $treatmentEnd) {
            throw ValidationException::withMessages(['schedule.effective_end_date' => 'The schedule cannot end after treatment ends.']);
        }
    }

    private function assertTreatmentDates(array $medication): void
    {
        $start = $medication['start_date'] ?? null;
        $end = $medication['end_date'] ?? null;
        if ($start !== null && $end !== null && $this->dateString($end) < $this->dateString($start)) {
            throw ValidationException::withMessages(['end_date' => 'The treatment end date cannot precede its start date.']);
        }
    }

    private function dateString(DateTimeInterface|string $date): string
    {
        return $date instanceof DateTimeInterface ? $date->format('Y-m-d') : substr($date, 0, 10);
    }

    private function changedValues(PatientMedication $record, array $changes): array
    {
        $previous = [];
        foreach ($changes as $key => $value) {
            $old = $record->getAttribute($key);
            if (in_array($key, ['start_date', 'end_date'], true)) {
                $oldValue = $old === null ? null : $this->dateString($old);
                $newValue = $value === null ? null : $this->dateString($value);
            } else {
                $oldValue = $old === null ? null : (string) $old;
                $newValue = $value === null ? null : (string) $value;
            }
            if ($oldValue !== $newValue) {
                $previous[$key] = $oldValue;
            }
        }

        return $previous;
    }

    private function changedScheduleValues(array $previous, array $next): array
    {
        $changed = [];
        foreach ($next as $key => $value) {
            $old = $previous[$key] ?? null;
            if ($old instanceof DateTimeInterface) {
                $old = in_array($key, ['effective_start_date', 'effective_end_date'], true) ? $old->format('Y-m-d') : $old->format(DATE_ATOM);
            }
            $oldValue = is_array($old) ? $old : ($old === null ? null : (string) $old);
            $newValue = is_array($value) ? $value : ($value === null ? null : (string) $value);
            if ($oldValue !== $newValue) {
                $changed[$key] = $old;
            }
        }

        return $changed;
    }

    private function snapshot(PatientMedication $record): array
    {
        return [
            'medication' => $record->only(self::MEDICATION_FIELDS + ['status']),
            'schedule' => $record->schedule?->only(['frequency_type', 'frequency_interval', 'scheduled_times', 'scheduled_days', 'timezone', 'effective_start_date', 'effective_end_date']),
        ];
    }

    private function appendHistory(PatientMedication $record, Authenticatable $actor, string $type, ?array $previous, array $next, ?string $reason): void
    {
        MedicationChangeHistory::query()->create([
            'patient_medication_id' => $record->id,
            'actor_user_id' => (int) $actor->getAuthIdentifier(),
            'change_type' => $type,
            'previous_values' => $previous,
            'new_values' => $next,
            'reason' => $reason,
            'created_at' => now(),
        ]);
    }

    private function audit(string $event, Authenticatable $actor, int $patientId, int $medicationId, ?string $from = null, ?string $to = null): void
    {
        try {
            $metadata = ['profile_id' => $patientId, 'component' => 'medication_management'];
            if ($from !== null && $to !== null) {
                $metadata['status_from'] = $from;
                $metadata['status_to'] = $to;
            }
            $this->audit->record(new AuditEvent(
                $event, AuditCategory::Medical, AuditEvent::ACTOR_USER, (int) $actor->getAuthIdentifier(),
                'patient_medication', $medicationId, new DateTimeImmutable('now', new DateTimeZone('UTC')),
                metadata: $metadata,
            ));
        } catch (Throwable $exception) {
            try {
                Log::channel(config('audit.operations_channel', 'operations'))->warning('medication.audit.failed', [
                    'event_type' => $event,
                    'actor_id' => $actor->getAuthIdentifier(),
                    'record_id' => $medicationId,
                    'exception_class' => $exception::class,
                ]);
            } catch (Throwable) {
            }
        }
    }
}
