<?php

namespace App\Modules\MedicationManagement\Contracts;

use App\Modules\MedicationManagement\Data\MedicationScheduleSnapshot;
use Illuminate\Contracts\Auth\Authenticatable;

interface MedicationScheduleReadContract
{
    /** @return list<MedicationScheduleSnapshot> Active prescribed schedules only; no dose occurrences or adherence state. */
    public function activeSchedulesForPatient(Authenticatable $principal, int $patientProfileId): array;

    /** Trusted scheduled generation read; snapshots contain active schedules only. @return list<MedicationScheduleSnapshot> */
    public function activeSchedulesForGeneration(int $afterMedicationId = 0, int $limit = 500): array;
}
