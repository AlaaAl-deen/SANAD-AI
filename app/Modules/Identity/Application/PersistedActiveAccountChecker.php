<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Contracts\ActiveAccountContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

final class PersistedActiveAccountChecker implements ActiveAccountContract
{
    public function isActive(Authenticatable $account): bool
    {
        if (! $account instanceof Model || ! $account->exists) {
            return false;
        }

        return $account->newQuery()
            ->whereKey($account->getAuthIdentifier())
            ->value('status') === 'active';
    }
}
