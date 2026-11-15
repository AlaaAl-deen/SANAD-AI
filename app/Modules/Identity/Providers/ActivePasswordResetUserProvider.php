<?php

namespace App\Modules\Identity\Providers;

use Illuminate\Auth\EloquentUserProvider;

class ActivePasswordResetUserProvider extends EloquentUserProvider
{
    public function retrieveByCredentials(array $credentials)
    {
        $user = parent::retrieveByCredentials($credentials);

        return $user !== null && $user->status === 'active' ? $user : null;
    }
}
