<?php

namespace App\Modules\Identity\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

interface ActiveAccountContract
{
    public function isActive(Authenticatable $account): bool;
}
