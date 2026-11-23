<?php

namespace App\Modules\CareNetwork\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

interface CareRelationshipAccessContract
{
    /** Check whether the authenticated caregiver has an exact active relationship, independent of clinical permissions. */
    public function hasActiveRelationship(Authenticatable $principal, int $patientProfileId): bool;

    /** Verify one exact relationship permission for the current caregiver and patient. */
    public function allows(Authenticatable $principal, int $patientProfileId, string $permissionGroup): bool;
}
