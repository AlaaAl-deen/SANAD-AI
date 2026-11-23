<?php

namespace App\Modules\CareNetwork\Data;

use InvalidArgumentException;

final readonly class PaginatedActiveLinkedPatientReferences
{
    /** @param list<ActiveLinkedPatientReference> $references */
    public function __construct(
        public array $references,
        public int $total,
        public int $currentPage,
        public int $perPage,
        public int $lastPage,
    ) {
        if ($total < 0) {
            throw new InvalidArgumentException('The total reference count cannot be negative.');
        }
        if ($currentPage < 1) {
            throw new InvalidArgumentException('The current page must be at least 1.');
        }
        if ($perPage < 1 || $perPage > 100) {
            throw new InvalidArgumentException('The page size must be between 1 and 100.');
        }

        $expectedLastPage = max(1, (int) ceil($total / $perPage));
        if ($lastPage !== $expectedLastPage) {
            throw new InvalidArgumentException('The last page must match the total and page size.');
        }

        foreach ($references as $reference) {
            if (! $reference instanceof ActiveLinkedPatientReference || $reference->patientProfileId < 1) {
                throw new InvalidArgumentException('References must contain valid patient profile references.');
            }
        }
        if (! array_is_list($references) || count($references) > $perPage) {
            throw new InvalidArgumentException('References must be a bounded list no larger than the page size.');
        }
    }
}
