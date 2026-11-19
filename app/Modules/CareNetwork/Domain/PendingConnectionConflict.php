<?php

namespace App\Modules\CareNetwork\Domain;

use RuntimeException;

final class PendingConnectionConflict extends RuntimeException
{
    public function __construct(public readonly PendingConnectionConflictReason $reason)
    {
        parent::__construct($reason->value);
    }
}
