<?php

namespace App\Modules\CareNetwork\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

interface CareRelationshipAccessContract
{
    /** Verify one exact relationship permission for the current caregiver and patient. */
    public function allows(Authenticatable $principal, int $patientProfileId, string $permissionGroup): bool;
}
