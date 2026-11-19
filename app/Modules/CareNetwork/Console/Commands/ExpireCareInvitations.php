<?php

namespace App\Modules\CareNetwork\Console\Commands;

use App\Modules\CareNetwork\Application\CaregiverRequestManager;
use App\Modules\CareNetwork\Application\CareInvitationManager;
use Illuminate\Console\Command;

final class ExpireCareInvitations extends Command
{
    protected $signature = 'care-network:expire-invitations';

    protected $description = 'Mark expired care invitations and release their pending patient-caregiver pair.';

    public function handle(CareInvitationManager $invitations, CaregiverRequestManager $requests): int
    {
        $count = $invitations->expireDue() + $requests->expireDue();
        $this->info("Expired {$count} care request(s).");

        return self::SUCCESS;
    }
}
