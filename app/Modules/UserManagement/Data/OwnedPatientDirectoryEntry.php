<?php

namespace App\Modules\UserManagement\Data;

/** Patient identity fields displayed in the owner's or representative's directory section. */
final readonly class OwnedPatientDirectoryEntry
{
    public function __construct(
        public int $patientProfileId,
        public string $patientNumber,
        public string $fullName,
        public ?string $dateOfBirth,
        public ?string $gender,
        public string $createdAt,
    ) {
        if ($patientProfileId < 1) {
            throw new \InvalidArgumentException('The patient profile ID must be positive.');
        }
    }
}
