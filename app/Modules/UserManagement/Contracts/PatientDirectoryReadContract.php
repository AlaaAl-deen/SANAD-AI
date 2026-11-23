<?php

namespace App\Modules\UserManagement\Contracts;

use App\Modules\UserManagement\Data\PatientDirectoryEntry;
use App\Modules\UserManagement\Data\PaginatedOwnedPatientDirectoryEntries;

/**
 * Published, minimal directory read contract for approved application-level
 * composition. It does not grant access to patient details.
 */
interface PatientDirectoryReadContract
{
    /** Return minimal identity only when the account owns or currently represents this exact profile. */
    public function workspaceIdentityForAccount(int $accountId, int $patientProfileId): ?PatientDirectoryEntry;

    /** @return list<PatientDirectoryEntry> */
    public function ownedOrRepresentedForAccount(int $accountId, ?string $search = null): array;

    /**
     * @param list<int> $patientProfileIds
     * @return list<PatientDirectoryEntry>
     */
    public function forPatientProfileIds(array $patientProfileIds, ?string $search = null): array;

    /** @param list<int> $patientProfileIds @return list<PatientDirectoryEntry> */
    public function resolvePatientProfileIds(array $patientProfileIds): array;

    public function paginateOwnedOrRepresentedForAccount(
        int $accountId,
        ?string $search,
        int $page,
        int $perPage = 20,
    ): PaginatedOwnedPatientDirectoryEntries;

    /**
     * Resolve a bounded set of caregiver directory candidates without granting
     * access to patient details or clinical data.
     *
     * Only positive PHP integer IDs are accepted. Invalid values are skipped;
     * duplicate valid IDs are removed while preserving their input order. More
     * than 100 distinct valid IDs are rejected with InvalidArgumentException.
     * Missing patient identities, and profiles owned by or represented by the
     * supplied account, are omitted. Returned entries preserve candidate input
     * order and expose only the patient profile ID (as an internal composition
     * key), patient number, and full name. Empty or entirely invalid input
     * returns an empty array without executing a database query.
     *
     * @param list<int> $candidatePatientProfileIds
     * @return list<PatientDirectoryEntry>
     */
    public function resolveCaregiverDirectoryEntries(int $accountId, array $candidatePatientProfileIds): array;
}
