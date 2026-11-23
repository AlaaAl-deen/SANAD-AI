<?php

namespace App\Application\PatientDirectory;

use App\Modules\UserManagement\Data\PatientDirectoryEntry;
use InvalidArgumentException;

/** Minimal caregiver-visible identities and independent pagination metadata. */
final readonly class PaginatedCaregiverPatientDirectoryEntries
{
    /** @param list<PatientDirectoryEntry> $entries */
    public function __construct(
        public array $entries,
        public int $total,
        public int $currentPage,
        public int $perPage,
        public int $lastPage,
    ) {
        if ($total < 0) {
            throw new InvalidArgumentException('The caregiver directory total cannot be negative.');
        }
        if ($currentPage < 1) {
            throw new InvalidArgumentException('The caregiver directory page must be at least 1.');
        }
        if ($perPage < 1 || $perPage > 100) {
            throw new InvalidArgumentException('The caregiver directory page size must be between 1 and 100.');
        }
        if ($lastPage !== max(1, (int) ceil($total / $perPage))) {
            throw new InvalidArgumentException('The caregiver directory last page must match the total and page size.');
        }
        if ($currentPage > $lastPage) {
            throw new InvalidArgumentException('The caregiver directory current page cannot exceed its last page.');
        }
        if (! array_is_list($entries) || count($entries) > $perPage) {
            throw new InvalidArgumentException('Caregiver entries must be a bounded list no larger than the page size.');
        }
        foreach ($entries as $entry) {
            if (! $entry instanceof PatientDirectoryEntry || $entry->patientProfileId < 1) {
                throw new InvalidArgumentException('Caregiver entries must contain valid minimal patient identities.');
            }
        }
        if ($total === 0 && ($currentPage !== 1 || $lastPage !== 1 || $entries !== [])) {
            throw new InvalidArgumentException('An empty caregiver directory must use page 1 with no entries.');
        }
    }
}
