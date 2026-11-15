<?php

namespace App\Modules\Identity\Listeners;

use App\Modules\Identity\Events\AccountReactivated;
use App\Modules\Identity\Events\AccountSuspended;
use App\Modules\Identity\Services\IdentityAudit;

class AuditAccountStatusChange
{
    public function __construct(private readonly IdentityAudit $audit) {}

    public function handle(AccountSuspended|AccountReactivated $event): void
    {
        $this->audit->record($event instanceof AccountSuspended ? 'account.suspended' : 'account.reactivated', $event->userId);
    }
}
