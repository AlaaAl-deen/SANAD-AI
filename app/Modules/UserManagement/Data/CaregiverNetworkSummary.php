<?php

namespace App\Modules\UserManagement\Data;

final readonly class CaregiverNetworkSummary
{
    public function __construct(
        public int $userId,
        public string $displayName,
    ) {}
}
