<?php

namespace App\Modules\Audit\Contracts;

use App\Modules\Audit\Data\AuditEvent;

interface AuditRecorder
{
    public function record(AuditEvent $event): void;
}
