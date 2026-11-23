<?php

namespace App\Modules\CareNetwork\Application;

use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\CareRelationshipStatus;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\CareNetwork\Models\CareRelationship;
use App\Modules\Identity\Contracts\AccountDirectoryContract;
use App\Modules\Identity\Contracts\ActiveAccountContract;
use App\Modules\UserManagement\Contracts\PatientAuthorizationProfileContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

final class CareRelationshipAccessChecker implements PatientDataAccessContract
{
    public function __construct(
        private readonly ActiveAccountContract $accounts,
        private readonly AccountDirectoryContract $accountDirectory,
        private readonly PatientAuthorizationProfileContract $profiles,
    ) {}

    public function allowsPatientSelfAccess(Authenticatable $principal, int $patientProfileId): bool
    {
        try {
            if ($patientProfileId < 1 || ! $this->isCurrentActivePrincipal($principal)) {
                return false;
            }

            $patient = $this->profiles->patientSummary($patientProfileId);

            return $patient !== null && $patient->accountOwnerId !== null
                && $patient->accountOwnerId === (int) $principal->getAuthIdentifier();
        } catch (\Throwable) {
            return false;
        }
    }

    public function allows(Authenticatable $principal, int $patientProfileId, string $permissionGroup): bool
    {
        $group = PermissionGroup::tryFrom($permissionGroup);
        if ($group === null) {
            return false;
        }

        return $this->allowsCaregiverPermission($principal, $patientProfileId, $group);
    }

    public function hasActiveRelationship(Authenticatable $principal, int $patientProfileId): bool
    {
        if ($patientProfileId < 1) {
            return false;
        }

        try {
            if (! $this->isCurrentActivePrincipal($principal)
                || $this->profiles->eligibleCaregiverSummary((int) $principal->getAuthIdentifier()) === null) {
                return false;
            }

            $patient = $this->profiles->patientSummary($patientProfileId);
            if ($patient === null) {
                return false;
            }

            if ($patient->accountOwnerId !== null) {
                if (! $this->accountDirectory->isActiveAccountId($patient->accountOwnerId)) {
                    return false;
                }
            } else {
                $representativeId = $this->profiles->currentAuthorizedRepresentativeAccountId($patientProfileId);
                if ($representativeId === null || $representativeId < 1
                    || ! $this->accountDirectory->isActiveAccountId($representativeId)) {
                    return false;
                }
            }

            return CareRelationship::query()->where('patient_profile_id', $patientProfileId)
                ->where('caregiver_user_id', $principal->getAuthIdentifier())
                ->where('status', CareRelationshipStatus::Active->value)
                ->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    public function allowsCaregiverPermission(
        Authenticatable $principal,
        int $patientProfileId,
        PermissionGroup $requiredPermission,
    ): bool {
        if ($patientProfileId < 1) {
            return false;
        }

        try {
            if (! $this->isCurrentActivePrincipal($principal)
                || $this->profiles->eligibleCaregiverSummary((int) $principal->getAuthIdentifier()) === null) {
                return false;
            }

            $patient = $this->profiles->patientSummary($patientProfileId);
            if ($patient === null) {
                return false;
            }

            if ($patient->accountOwnerId !== null) {
                // A linked but inactive account is never eligible through its representative.
                if (! $this->accountDirectory->isActiveAccountId($patient->accountOwnerId)) {
                    return false;
                }
            } else {
                $representativeId = $this->profiles->currentAuthorizedRepresentativeAccountId($patientProfileId);
                if ($representativeId === null || $representativeId < 1
                    || ! $this->accountDirectory->isActiveAccountId($representativeId)) {
                    return false;
                }
            }

            return CareRelationship::query()->where('patient_profile_id', $patientProfileId)
                ->where('caregiver_user_id', $principal->getAuthIdentifier())
                ->where('status', CareRelationshipStatus::Active->value)
                ->whereHas('permissionGroups', static fn ($query) => $query->where('permission_group', $requiredPermission->value))
                ->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    private function isCurrentActivePrincipal(Authenticatable $principal): bool
    {
        if (! $principal instanceof Model || ! $principal->exists || ! $this->isCurrentPrincipal($principal)) {
            return false;
        }

        return $this->accounts->isActive($principal);
    }

    private function isCurrentPrincipal(Model $principal): bool
    {
        $current = Auth::user();

        return $current instanceof Model
            && $current->exists
            && (string) $current->getAuthIdentifier() === (string) $principal->getAuthIdentifier();
    }
}
