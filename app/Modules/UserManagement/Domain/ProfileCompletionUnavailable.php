<?php

namespace App\Modules\UserManagement\Domain;

use RuntimeException;
use Throwable;

class ProfileCompletionUnavailable extends RuntimeException
{
    public function __construct(Throwable $previous)
    {
        parent::__construct('Profile completion could not be verified.', previous: $previous);
    }
}
