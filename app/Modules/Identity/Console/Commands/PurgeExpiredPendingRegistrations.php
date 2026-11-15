<?php

namespace App\Modules\Identity\Console\Commands;

use App\Modules\Identity\Models\PendingRegistration;
use Illuminate\Console\Command;

class PurgeExpiredPendingRegistrations extends Command
{
    protected $signature = 'identity:purge-expired-pending-registrations';

    protected $description = 'Delete expired pending Identity registrations';

    public function handle(): int
    {
        $deleted = PendingRegistration::query()->where('registration_expires_at', '<=', now('UTC'))->delete();
        $this->info("Deleted {$deleted} expired pending registration(s).");

        return self::SUCCESS;
    }
}
