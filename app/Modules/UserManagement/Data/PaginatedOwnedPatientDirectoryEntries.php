<?php

namespace App\Modules\UserManagement\Data;

use InvalidArgumentException;

final readonly class PaginatedOwnedPatientDirectoryEntries
{
    /** @param list<OwnedPatientDirectoryEntry> $entries */
    public function __construct(
        public array $entries,
        public int $total,
        public int $currentPage,
        public int $perPage,
        public int $lastPage,
    ) {
        if ($total < 0) {
            throw new InvalidArgumentException('The directory total cannot be negative.');
        }
        if ($currentPage < 1) {
            throw new InvalidArgumentException('The current page must be at least 1.');
        }
        if ($perPage < 1 || $perPage > 100) {
            throw new InvalidArgumentException('The page size must be between 1 and 100.');
        }
        if ($lastPage !== max(1, (int) ceil($total / $perPage))) {
            throw new InvalidArgumentException('The last page must match the total and page size.');
        }
        if (! array_is_list($entries) || count($entries) > $perPage) {
            throw new InvalidArgumentException('Directory entries must be a bounded list no larger than the page size.');
        }
        foreach ($entries as $entry) {
            if (! $entry instanceof OwnedPatientDirectoryEntry) {
                throw new InvalidArgumentException('Directory entries must contain owned patient directory entries.');
            }
        }
        if ($currentPage > $lastPage) {
            throw new InvalidArgumentException('The current page cannot exceed the last page.');
        }
    }
}
