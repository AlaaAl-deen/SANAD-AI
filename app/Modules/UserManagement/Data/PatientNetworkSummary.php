<?php

namespace App\Modules\UserManagement\Data;

final readonly class PatientNetworkSummary
{
    public function __construct(
        public int $patientProfileId,
        public ?int $accountOwnerId,
        public string $displayName,
    ) {}
}
