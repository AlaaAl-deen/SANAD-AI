<?php

namespace App\Application\PatientDirectory;

use App\Modules\UserManagement\Data\PaginatedOwnedPatientDirectoryEntries;

/** Independently paginated patient-directory sections; this is not an authorization grant. */
final readonly class PatientDirectoryResult
{
    public function __construct(
        public PaginatedOwnedPatientDirectoryEntries $ownedOrRepresented,
        public PaginatedCaregiverPatientDirectoryEntries $caregiverLinked,
    ) {}
}
