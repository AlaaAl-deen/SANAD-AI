<?php

namespace App\Application\DashboardNavigation;

use InvalidArgumentException;

/** Read-only navigation visibility hints; backend authorization remains authoritative. */
final readonly class DashboardNavigationContext
{
    public function __construct(
        public ?int $patientProfileId,
        public bool $canViewHealthData,
        public bool $canViewMedications,
        public bool $canViewAdherence,
    ) {
        if ($patientProfileId !== null && $patientProfileId < 1) {
            throw new InvalidArgumentException('The patient profile ID must be positive when supplied.');
        }

        if ($patientProfileId === null && ($canViewHealthData || $canViewMedications || $canViewAdherence)) {
            throw new InvalidArgumentException('Patient-specific capabilities require a patient profile ID.');
        }
    }
}
