<?php

namespace App\Modules\CareNetwork\Contracts;

use App\Modules\CareNetwork\Domain\PermissionGroup;
use Illuminate\Contracts\Auth\Authenticatable;

/** Published access contract for patient-owned data consumers. */
interface PatientDataAccessContract extends CareRelationshipAccessContract
{
    /** Verify active-account ownership of the requested patient profile without requiring a care relationship. */
    public function allowsPatientSelfAccess(Authenticatable $principal, int $patientProfileId): bool;

    /** Consumers select the required permission in server code, never from client input. */
    public function allowsCaregiverPermission(
        Authenticatable $principal,
        int $patientProfileId,
        PermissionGroup $requiredPermission,
    ): bool;
}
