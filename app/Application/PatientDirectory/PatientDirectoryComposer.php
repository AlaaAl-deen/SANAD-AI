<?php

namespace App\Application\PatientDirectory;

use App\Modules\CareNetwork\Contracts\ActiveLinkedPatientReferenceContract;
use App\Modules\UserManagement\Contracts\PatientDirectoryReadContract;
use App\Modules\UserManagement\Data\PaginatedOwnedPatientDirectoryEntries;

/**
 * Host-level directory composition only. It does not make authorization
 * decisions for patient details or clinical operations.
 */
final class PatientDirectoryComposer
{
    private const OWNED_PER_PAGE = 20;

    private const CAREGIVER_PER_PAGE = 20;

    private const REFERENCE_BATCH_SIZE = 100;

    public function __construct(
        private readonly PatientDirectoryReadContract $patients,
        private readonly ActiveLinkedPatientReferenceContract $linkedPatients,
    ) {}

    public function forAccount(
        int $accountId,
        ?string $search = null,
        int $page = 1,
        int $caregiverPage = 1,
    ): PatientDirectoryResult {
        $page = max(1, $page);
        $caregiverPage = max(1, $caregiverPage);
        $search = $search === null ? null : trim($search);
        $search = $search === '' ? null : $search;

        if ($accountId < 1) {
            return new PatientDirectoryResult(
                new PaginatedOwnedPatientDirectoryEntries([], 0, 1, self::OWNED_PER_PAGE, 1),
                new PaginatedCaregiverPatientDirectoryEntries([], 0, 1, self::CAREGIVER_PER_PAGE, 1),
            );
        }

        $ownedOrRepresented = $this->patients->paginateOwnedOrRepresentedForAccount(
            $accountId,
            $search,
            $page,
            self::OWNED_PER_PAGE,
        );

        [$caregiverEntries, $caregiverTotal] = $this->scanCaregiverPage($accountId, $caregiverPage);
        if ($caregiverTotal === 0) {
            $caregiverResult = new PaginatedCaregiverPatientDirectoryEntries(
                [], 0, 1, self::CAREGIVER_PER_PAGE, 1,
            );
        } else {
            $lastPage = max(1, (int) ceil($caregiverTotal / self::CAREGIVER_PER_PAGE));
            if ($caregiverPage > $lastPage) {
                [$caregiverEntries] = $this->scanCaregiverPage($accountId, $lastPage);
                $caregiverPage = $lastPage;
            }
            $caregiverResult = new PaginatedCaregiverPatientDirectoryEntries(
                $caregiverEntries,
                $caregiverTotal,
                $caregiverPage,
                self::CAREGIVER_PER_PAGE,
                $lastPage,
            );
        }

        return new PatientDirectoryResult($ownedOrRepresented, $caregiverResult);
    }

    /**
     * Scan bounded relationship pages, count only identities UserManagement
     * resolves, and retain at most one display page.
     *
     * @return array{list<\App\Modules\UserManagement\Data\PatientDirectoryEntry>, int}
     */
    private function scanCaregiverPage(int $accountId, int $targetPage): array
    {
        $entries = [];
        $visibleTotal = 0;
        $referencePage = 1;
        $lastReferencePage = 1;

        do {
            $batch = $this->linkedPatients->paginateForCaregiverAccount(
                $accountId,
                $referencePage,
                self::REFERENCE_BATCH_SIZE,
            );
            if ($referencePage === 1) {
                $lastReferencePage = $batch->lastPage;
            }

            $candidateIds = array_map(
                static fn ($reference): int => $reference->patientProfileId,
                $batch->references,
            );
            $resolved = $candidateIds === []
                ? []
                : $this->patients->resolveCaregiverDirectoryEntries($accountId, $candidateIds);
            $resolvedById = [];
            foreach ($resolved as $entry) {
                $resolvedById[$entry->patientProfileId] = $entry;
            }

            foreach ($candidateIds as $candidateId) {
                if (! isset($resolvedById[$candidateId])) {
                    continue;
                }

                if (intdiv($visibleTotal, self::CAREGIVER_PER_PAGE) + 1 === $targetPage) {
                    $entries[] = $resolvedById[$candidateId];
                }
                $visibleTotal++;
            }

            $referencePage++;
        } while ($referencePage <= $lastReferencePage);

        return [$entries, $visibleTotal];
    }
}
