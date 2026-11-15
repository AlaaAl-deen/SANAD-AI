<?php

namespace App\Modules\Audit\Data;

final class AuditPurgeResult
{
    public function __construct(
        public readonly int $logsDeleted = 0,
        public readonly int $holdsDeleted = 0,
        public readonly int $heldSkipped = 0,
        public readonly bool $dryRun = false,
    ) {}
}
