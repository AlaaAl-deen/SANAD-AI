<?php

namespace Tests\Unit\Modules\UserManagement;

use App\Modules\UserManagement\Data\OwnedPatientDirectoryEntry;
use App\Modules\UserManagement\Data\PaginatedOwnedPatientDirectoryEntries;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class PaginatedOwnedPatientDirectoryEntriesTest extends TestCase
{
    public function test_valid_empty_result_uses_page_one_and_last_page_one(): void
    {
        $result = new PaginatedOwnedPatientDirectoryEntries([], 0, 1, 20, 1);

        $this->assertSame([], $result->entries);
        $this->assertSame(0, $result->total);
        $this->assertSame(1, $result->currentPage);
        $this->assertSame(1, $result->lastPage);
    }

    public function test_valid_non_empty_page_preserves_entries_and_metadata(): void
    {
        $entries = [
            new OwnedPatientDirectoryEntry(1, 'PAT-1', 'First patient', null, null, '2026-11-22'),
            new OwnedPatientDirectoryEntry(2, 'PAT-2', 'Second patient', null, null, '2026-11-22'),
        ];

        $result = new PaginatedOwnedPatientDirectoryEntries($entries, 5, 2, 2, 3);

        $this->assertSame($entries, $result->entries);
        $this->assertSame(5, $result->total);
        $this->assertSame(2, $result->currentPage);
        $this->assertSame(2, $result->perPage);
        $this->assertSame(3, $result->lastPage);
    }

    public function test_empty_result_rejects_current_page_greater_than_last_page(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The current page cannot exceed the last page.');

        new PaginatedOwnedPatientDirectoryEntries([], 0, 2, 20, 1);
    }

    public function test_non_empty_result_rejects_current_page_greater_than_last_page(): void
    {
        $entry = new OwnedPatientDirectoryEntry(1, 'PAT-1', 'Patient', null, null, '2026-11-22');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The current page cannot exceed the last page.');

        new PaginatedOwnedPatientDirectoryEntries([$entry], 1, 2, 20, 1);
    }
}
