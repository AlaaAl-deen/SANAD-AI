<?php

namespace App\Modules\MedicationManagement\Application;

use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\MedicationManagement\Contracts\MedicationScheduleReadContract;
use App\Modules\MedicationManagement\Data\MedicationScheduleSnapshot;
use App\Modules\MedicationManagement\Models\PatientMedication;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Throwable;

final class MedicationScheduleReader implements MedicationScheduleReadContract
{
    public function __construct(private readonly PatientDataAccessContract $access) {}

    public function activeSchedulesForPatient(Authenticatable $principal, int $patientProfileId): array
    {
        try {
            $allowed = $this->access->allowsPatientSelfAccess($principal, $patientProfileId)
                || $this->access->allowsCaregiverPermission($principal, $patientProfileId, PermissionGroup::MedicationsManage);
        } catch (Throwable) {
            $allowed = false;
        }
        if (! $allowed) {
            throw new AuthorizationException('You are not authorized to access this patient schedule.');
        }

        return $this->snapshots(PatientMedication::query()->where('patient_id', $patientProfileId)->where('status', 'ACTIVE')
            ->with('schedule')->orderBy('id')->get(), true);
    }

    public function activeSchedulesForGeneration(int $afterMedicationId = 0, int $limit = 500): array
    {
        $limit = max(1, min($limit, 500));

        return $this->snapshots(PatientMedication::query()->where('status', 'ACTIVE')->where('id', '>', max(0, $afterMedicationId))
            ->with('schedule')->orderBy('id')->limit($limit)->get());
    }

    private function snapshots($medications, bool $currentlyEffectiveOnly = false): array
    {
        return $medications->filter(static function (PatientMedication $medication) use ($currentlyEffectiveOnly): bool {
            if ($medication->schedule === null) {
                return false;
            }
            if (! $currentlyEffectiveOnly) {
                return true;
            }
            $schedule = $medication->schedule;
            $localToday = now($schedule->timezone)->toDateString();

            return $schedule->effective_start_date->toDateString() <= $localToday
                && ($schedule->effective_end_date === null || $schedule->effective_end_date->toDateString() >= $localToday)
                && $medication->start_date->toDateString() <= $localToday
                && ($medication->end_date === null || $medication->end_date->toDateString() >= $localToday);
        })
            ->map(static function (PatientMedication $medication): MedicationScheduleSnapshot {
                $schedule = $medication->schedule;

                return new MedicationScheduleSnapshot(
                    medicationId: (int) $medication->id,
                    patientProfileId: (int) $medication->patient_id,
                    medicationName: $medication->medication_name,
                    strength: $medication->strength,
                    dosageValue: (string) $medication->dosage_value,
                    dosageUnit: $medication->dosage_unit,
                    route: $medication->route,
                    frequencyType: $schedule->frequency_type,
                    frequencyInterval: $schedule->frequency_interval === null ? null : (int) $schedule->frequency_interval,
                    scheduledTimes: $schedule->scheduled_times ?? [],
                    scheduledDays: $schedule->scheduled_days ?? [],
                    timezone: $schedule->timezone,
                    effectiveStartDate: $schedule->effective_start_date->toDateString(),
                    effectiveEndDate: $schedule->effective_end_date?->toDateString(),
                    scheduleId: (int) $schedule->id,
                    medicationStatus: $medication->status,
                    medicationStartDate: $medication->start_date->toDateString(),
                    medicationEndDate: $medication->end_date?->toDateString(),
                );
            })->all();
    }
}
