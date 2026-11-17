<?php

namespace App\Modules\UserManagement\Domain;

enum PersonalProfileProvisioningResult: string
{
    case Created = 'created';

    case AlreadyPresent = 'already_present';
}
