<?php

namespace App\Modules\UserManagement\Contracts;

/** Additional published profile data required by CareNetwork authorization decisions. */
interface PatientAuthorizationProfileContract extends CareNetworkProfileContract
{
    /** Return the current representative account ID, or null when no assignment exists. */
    public function currentAuthorizedRepresentativeAccountId(int $patientProfileId): ?int;

    /** @return list<int> Patient profile IDs currently represented by this account. */
    public function patientProfileIdsForRepresentative(int $representativeUserId): array;
}
