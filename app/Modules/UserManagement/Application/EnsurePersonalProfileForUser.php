<?php

namespace App\Modules\UserManagement\Application;

use App\Modules\UserManagement\Domain\PersonalProfileProvisioningResult;
use App\Modules\UserManagement\Domain\PersonalProfileRepository;
use InvalidArgumentException;

class EnsurePersonalProfileForUser
{
    public function __construct(private readonly PersonalProfileRepository $profiles) {}

    public function execute(int $userId): PersonalProfileProvisioningResult
    {
        if ($userId < 1) {
            throw new InvalidArgumentException('A positive account ID is required.');
        }

        return $this->profiles->ensureForUser($userId);
    }
}
