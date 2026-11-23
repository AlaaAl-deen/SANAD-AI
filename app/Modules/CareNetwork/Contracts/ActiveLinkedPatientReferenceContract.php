<?php

namespace App\Modules\CareNetwork\Contracts;

use App\Modules\CareNetwork\Data\ActiveLinkedPatientReference;
use App\Modules\CareNetwork\Data\PaginatedActiveLinkedPatientReferences;

/**
 * Published read contract for application-level composition of a caregiver's
 * active CareNetwork patient links. This is not an authorization decision.
 */
interface ActiveLinkedPatientReferenceContract
{
    /**
     * @return list<ActiveLinkedPatientReference>
     */
    public function forCaregiverAccount(int $caregiverAccountId): array;

    public function paginateForCaregiverAccount(
        int $caregiverAccountId,
        int $page = 1,
        int $perPage = 20,
    ): PaginatedActiveLinkedPatientReferences;
}
