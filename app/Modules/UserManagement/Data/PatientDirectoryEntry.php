<?php

namespace App\Modules\UserManagement\Data;

/**
 * Minimal patient directory data approved for cross-module composition.
 */
final readonly class PatientDirectoryEntry
{
    public function __construct(
        public int $patientProfileId,
        public string $patientNumber,
        public string $fullName,
    ) {}
}
