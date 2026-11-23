<?php

namespace App\Application\DashboardNavigation;

use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use Illuminate\Contracts\Auth\Authenticatable;

final class DashboardNavigationCapabilityPresenter
{
    public function __construct(private readonly PatientDataAccessContract $patientDataAccess) {}

    public function forPatientContext(Authenticatable $principal, mixed $patientProfileId): DashboardNavigationContext
    {
        $patientProfileId = $this->normalizePatientProfileId($patientProfileId);
        if ($patientProfileId === null) {
            return new DashboardNavigationContext(null, false, false, false);
        }

        if ($this->patientDataAccess->allowsPatientSelfAccess($principal, $patientProfileId)) {
            return new DashboardNavigationContext($patientProfileId, true, true, true);
        }

        return new DashboardNavigationContext(
            $patientProfileId,
            $this->patientDataAccess->allowsCaregiverPermission($principal, $patientProfileId, PermissionGroup::HealthDataView),
            $this->patientDataAccess->allowsCaregiverPermission($principal, $patientProfileId, PermissionGroup::MedicationsManage),
            $this->patientDataAccess->allowsCaregiverPermission($principal, $patientProfileId, PermissionGroup::MedicationAdherenceManage),
        );
    }

    private function normalizePatientProfileId(mixed $patientProfileId): ?int
    {
        if (is_int($patientProfileId)) {
            return $patientProfileId > 0 ? $patientProfileId : null;
        }

        if (! is_string($patientProfileId) || ! ctype_digit($patientProfileId)) {
            return null;
        }

        $normalized = ltrim($patientProfileId, '0');
        if ($normalized === '') {
            return null;
        }

        $maximum = (string) PHP_INT_MAX;
        if (strlen($normalized) > strlen($maximum)
            || (strlen($normalized) === strlen($maximum) && strcmp($normalized, $maximum) > 0)) {
            return null;
        }

        return (int) $normalized;
    }
}
