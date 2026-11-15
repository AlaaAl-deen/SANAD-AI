<?php

namespace App\Modules\Identity\Listeners;

use App\Models\User;
use App\Modules\Identity\Events\AccountSuspended;
use Illuminate\Support\Facades\DB;

class RevokeSuspendedAccountAccess
{
    public function handle(AccountSuspended $event): void
    {
        DB::transaction(function () use ($event): void {
            DB::table('sessions')->where('user_id', $event->userId)->delete();
            User::query()->find($event->userId)?->tokens()->delete();
        });
    }
}
