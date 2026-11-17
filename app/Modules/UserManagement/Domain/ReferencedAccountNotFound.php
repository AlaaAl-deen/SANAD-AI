<?php

namespace App\Modules\UserManagement\Domain;

use RuntimeException;
use Throwable;

class ReferencedAccountNotFound extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('The referenced account does not exist.', 0, $previous);
    }
}
