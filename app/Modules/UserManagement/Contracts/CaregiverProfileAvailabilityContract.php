<?php

namespace App\Modules\UserManagement\Contracts;

interface CaregiverProfileAvailabilityContract
{
    /**
     * Check whether the Personal Profile already has its Caregiver Profile.
     *
     * Callers remain responsible for verifying ownership, completion, and
     * initial Caregiver role eligibility through their approved contracts.
     */
    public function existsForPersonalProfile(int $personalProfileId): bool;
}
