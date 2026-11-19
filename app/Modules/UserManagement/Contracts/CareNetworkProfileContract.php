<?php

namespace App\Modules\UserManagement\Contracts;

use App\Modules\UserManagement\Data\CaregiverNetworkSummary;
use App\Modules\UserManagement\Data\PatientNetworkSummary;

interface CareNetworkProfileContract
{
    public function patientSummary(int $patientProfileId): ?PatientNetworkSummary;

    public function eligiblePatientSummaryForAccount(int $userId): ?PatientNetworkSummary;

    /** @return list<PatientNetworkSummary> */
    public function patientSummariesForAccount(int $userId): array;

    public function eligibleCaregiverSummary(int $userId): ?CaregiverNetworkSummary;

    public function caregiverDisplayName(int $userId): ?string;
}
