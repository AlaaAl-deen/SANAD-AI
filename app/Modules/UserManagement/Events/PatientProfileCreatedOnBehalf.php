<?php

namespace App\Modules\UserManagement\Events;

/**
 * Published integration event emitted inside the patient-creation transaction.
 */
final readonly class PatientProfileCreatedOnBehalf
{
    public function __construct(
        public int $patientProfileId,
        public int $creatorUserId,
    ) {}
}
