<?php

namespace App\Modules\CareNetwork\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

interface AuthorizedRepresentativeCheckContract
{
    /**
     * Check a persisted, authenticated, active account against one patient.
     * Callers must still retain normal authentication and account middleware.
     */
    public function allows(Authenticatable $principal, int $patientProfileId): bool;
}
