<?php

namespace App\Modules\Identity\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

class AccountReactivated implements ShouldDispatchAfterCommit
{
    public function __construct(public readonly int $userId) {}
}
