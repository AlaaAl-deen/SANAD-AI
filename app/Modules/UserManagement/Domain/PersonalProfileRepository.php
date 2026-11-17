<?php

namespace App\Modules\UserManagement\Domain;

interface PersonalProfileRepository
{
    public function ensureForUser(int $userId): PersonalProfileProvisioningResult;
}
