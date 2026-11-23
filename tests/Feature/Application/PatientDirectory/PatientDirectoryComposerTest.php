<?php

namespace Tests\Feature\Application\PatientDirectory;

use App\Application\PatientDirectory\PaginatedCaregiverPatientDirectoryEntries;
use App\Application\PatientDirectory\PatientDirectoryComposer;
use App\Application\PatientDirectory\PatientDirectoryResult;
use App\Modules\CareNetwork\Application\ActiveLinkedPatientReferenceReader;
use App\Modules\CareNetwork\Contracts\ActiveLinkedPatientReferenceContract;
use App\Modules\CareNetwork\Data\ActiveLinkedPatientReference;
use App\Modules\CareNetwork\Data\PaginatedActiveLinkedPatientReferences;
use App\Modules\UserManagement\Application\PatientDirectoryReader;
use App\Modules\UserManagement\Contracts\PatientDirectoryReadContract;
use App\Modules\UserManagement\Data\OwnedPatientDirectoryEntry;
use App\Modules\UserManagement\Data\PaginatedOwnedPatientDirectoryEntries;
use App\Modules\UserManagement\Data\PatientDirectoryEntry;
use InvalidArgumentException;
use Mockery;
use Tests\TestCase;

class PatientDirectoryComposerTest extends TestCase
{
    public function test_it_composes_both_sections_with_independent_page_values_and_preserves_care_network_order(): void
    {
        $ownedEntry = $this->ownedEntry(10, 'P-010', 'Owned patient');
        $patients = Mockery::mock(PatientDirectoryReadContract::class);
        $patients->shouldReceive('paginateOwnedOrRepresentedForAccount')->once()->with(7, 'patient', 4, 20)
            ->andReturn($this->ownedPage([$ownedEntry], 61, 4, 20, 4));
        $candidateIds = [50, 20, ...range(21, 39)];
        $patients->shouldReceive('resolveCaregiverDirectoryEntries')->once()->with(7, $candidateIds)
            ->andReturn(array_reverse(array_map(fn (int $id): PatientDirectoryEntry => $this->entry($id, 'P-'.$id, 'Patient '.$id), $candidateIds)));
        $patients->shouldNotReceive('ownedOrRepresentedForAccount');
        $patients->shouldNotReceive('forPatientProfileIds');
        $patients->shouldNotReceive('resolvePatientProfileIds');

        $references = Mockery::mock(ActiveLinkedPatientReferenceContract::class);
        $references->shouldReceive('paginateForCaregiverAccount')->once()->with(7, 1, 100)
            ->andReturn($this->referencePage($candidateIds, 21, 1, 100, 1));
        $references->shouldNotReceive('forCaregiverAccount');

        $result = $this->composer($patients, $references)->forAccount(7, ' patient ', 4, 2);

        $this->assertInstanceOf(PatientDirectoryResult::class, $result);
        $this->assertSame([$ownedEntry], $result->ownedOrRepresented->entries);
        $this->assertSame(4, $result->ownedOrRepresented->currentPage);
        $this->assertSame(20, $result->ownedOrRepresented->perPage);
        $this->assertSame(61, $result->ownedOrRepresented->total);
        $this->assertSame(4, $result->ownedOrRepresented->lastPage);
        $this->assertSame([39], array_map(static fn ($entry) => $entry->patientProfileId, $result->caregiverLinked->entries));
        $this->assertSame(2, $result->caregiverLinked->currentPage);
        $this->assertSame(20, $result->caregiverLinked->perPage);
        $this->assertSame(21, $result->caregiverLinked->total);
        $this->assertSame(2, $result->caregiverLinked->lastPage);
        $this->assertSame(['patientProfileId', 'patientNumber', 'fullName'], array_keys(get_object_vars($result->caregiverLinked->entries[0])));
    }

    public function test_it_scans_multiple_bounded_batches_and_retains_only_the_requested_page(): void
    {
        $patients = Mockery::mock(PatientDirectoryReadContract::class);
        $patients->shouldReceive('paginateOwnedOrRepresentedForAccount')->once()->andReturn($this->ownedPage([], 0));
        $referenceIds = [range(1, 100), range(101, 200), range(201, 205)];
        $references = Mockery::mock(ActiveLinkedPatientReferenceContract::class);
        foreach ($referenceIds as $index => $ids) {
            $page = $index + 1;
            $references->shouldReceive('paginateForCaregiverAccount')->once()->with(7, $page, 100)
                ->andReturn($this->referencePage($ids, 205, $page, 100, 3));
            $resolved = array_map(fn (int $id): PatientDirectoryEntry => $this->entry($id, 'P-'.$id, 'Patient '.$id), $ids);
            $patients->shouldReceive('resolveCaregiverDirectoryEntries')->once()->with(7, $ids)
                ->andReturn(array_reverse($resolved));
        }
        $references->shouldNotReceive('forCaregiverAccount');

        $result = $this->composer($patients, $references)->forAccount(7, null, 1, 3);

        $this->assertSame(205, $result->caregiverLinked->total);
        $this->assertSame(11, $result->caregiverLinked->lastPage);
        $this->assertSame(3, $result->caregiverLinked->currentPage);
        $this->assertSame(range(41, 60), array_map(static fn ($entry) => $entry->patientProfileId, $result->caregiverLinked->entries));
    }

    public function test_missing_and_owned_or_represented_candidates_do_not_inflate_visible_totals(): void
    {
        $patients = Mockery::mock(PatientDirectoryReadContract::class);
        $patients->shouldReceive('paginateOwnedOrRepresentedForAccount')->once()->andReturn($this->ownedPage([], 25, 2, 20, 2));
        $patients->shouldReceive('resolveCaregiverDirectoryEntries')->once()->with(7, range(1, 25))
            // UserManagement omits unresolved identities and all profiles owned by or represented by account 7,
            // including profiles that are not on the currently requested owned-section page.
            ->andReturn(array_map(fn (int $id): PatientDirectoryEntry => $this->entry($id, 'P-'.$id, 'Patient '.$id), range(1, 21)));
        $references = Mockery::mock(ActiveLinkedPatientReferenceContract::class);
        $references->shouldReceive('paginateForCaregiverAccount')->once()->with(7, 1, 100)
            ->andReturn($this->referencePage(range(1, 25), 25, 1, 100, 1));
        $references->shouldNotReceive('forCaregiverAccount');

        $result = $this->composer($patients, $references)->forAccount(7, null, 5, 1);

        $this->assertSame(21, $result->caregiverLinked->total);
        $this->assertSame(2, $result->caregiverLinked->lastPage);
        $this->assertSame(20, count($result->caregiverLinked->entries));
        $this->assertSame(range(1, 20), array_map(static fn ($entry) => $entry->patientProfileId, $result->caregiverLinked->entries));
        $this->assertSame(2, $result->ownedOrRepresented->currentPage);
    }

    public function test_out_of_range_caregiver_page_rescans_bounded_references_for_the_last_page(): void
    {
        $ids = range(1, 25);
        $resolved = array_map(fn (int $id): PatientDirectoryEntry => $this->entry($id, 'P-'.$id, 'Patient '.$id), range(1, 21));
        $patients = Mockery::mock(PatientDirectoryReadContract::class);
        $patients->shouldReceive('paginateOwnedOrRepresentedForAccount')->once()->andReturn($this->ownedPage([], 0));
        $patients->shouldReceive('resolveCaregiverDirectoryEntries')->twice()->with(7, $ids)->andReturn($resolved);
        $references = Mockery::mock(ActiveLinkedPatientReferenceContract::class);
        $references->shouldReceive('paginateForCaregiverAccount')->twice()->with(7, 1, 100)
            ->andReturn($this->referencePage($ids, 25, 1, 100, 1));
        $references->shouldNotReceive('forCaregiverAccount');

        $result = $this->composer($patients, $references)->forAccount(7, null, 2, 99);

        $this->assertSame(21, $result->caregiverLinked->total);
        $this->assertSame(2, $result->caregiverLinked->lastPage);
        $this->assertSame(2, $result->caregiverLinked->currentPage);
        $this->assertSame([21], array_map(static fn ($entry) => $entry->patientProfileId, $result->caregiverLinked->entries));
    }

    public function test_empty_caregiver_results_normalize_to_page_one_and_independent_sections_can_be_empty(): void
    {
        $patients = Mockery::mock(PatientDirectoryReadContract::class);
        $patients->shouldReceive('paginateOwnedOrRepresentedForAccount')->once()->with(7, null, 1, 20)
            ->andReturn($this->ownedPage([], 0));
        $patients->shouldReceive('resolveCaregiverDirectoryEntries')->once()->with(7, [88])->andReturn([]);
        $references = Mockery::mock(ActiveLinkedPatientReferenceContract::class);
        $references->shouldReceive('paginateForCaregiverAccount')->once()->with(7, 1, 100)
            ->andReturn($this->referencePage([88], 1, 1, 100, 1));
        $references->shouldNotReceive('forCaregiverAccount');

        $result = $this->composer($patients, $references)->forAccount(7, null, 0, 50);

        $this->assertSame([], $result->ownedOrRepresented->entries);
        $this->assertSame([], $result->caregiverLinked->entries);
        $this->assertSame(0, $result->caregiverLinked->total);
        $this->assertSame(1, $result->caregiverLinked->currentPage);
        $this->assertSame(1, $result->caregiverLinked->lastPage);
    }

    public function test_each_directory_section_can_be_empty_independently(): void
    {
        $ownedEntry = $this->ownedEntry(10, 'P-010', 'Owned patient');
        $ownedOnlyPatients = Mockery::mock(PatientDirectoryReadContract::class);
        $ownedOnlyPatients->shouldReceive('paginateOwnedOrRepresentedForAccount')->once()
            ->andReturn($this->ownedPage([$ownedEntry], 1));
        $ownedOnlyPatients->shouldReceive('resolveCaregiverDirectoryEntries')->once()->with(7, [99])->andReturn([]);
        $ownedOnlyReferences = Mockery::mock(ActiveLinkedPatientReferenceContract::class);
        $ownedOnlyReferences->shouldReceive('paginateForCaregiverAccount')->once()
            ->andReturn($this->referencePage([99], 1, 1, 100, 1));

        $ownedOnly = $this->composer($ownedOnlyPatients, $ownedOnlyReferences)->forAccount(7);
        $this->assertSame([$ownedEntry], $ownedOnly->ownedOrRepresented->entries);
        $this->assertSame([], $ownedOnly->caregiverLinked->entries);

        $caregiverOnlyPatients = Mockery::mock(PatientDirectoryReadContract::class);
        $caregiverOnlyPatients->shouldReceive('paginateOwnedOrRepresentedForAccount')->once()
            ->andReturn($this->ownedPage([], 0));
        $caregiverOnlyPatients->shouldReceive('resolveCaregiverDirectoryEntries')->once()->with(7, [20])
            ->andReturn([$this->entry(20, 'P-020', 'Linked patient')]);
        $caregiverOnlyReferences = Mockery::mock(ActiveLinkedPatientReferenceContract::class);
        $caregiverOnlyReferences->shouldReceive('paginateForCaregiverAccount')->once()
            ->andReturn($this->referencePage([20], 1, 1, 100, 1));

        $caregiverOnly = $this->composer($caregiverOnlyPatients, $caregiverOnlyReferences)->forAccount(7);
        $this->assertSame([], $caregiverOnly->ownedOrRepresented->entries);
        $this->assertSame([20], array_map(static fn ($entry) => $entry->patientProfileId, $caregiverOnly->caregiverLinked->entries));
    }

    public function test_invalid_account_returns_empty_sections_without_reading_either_contract(): void
    {
        $patients = Mockery::mock(PatientDirectoryReadContract::class);
        $patients->shouldNotReceive('paginateOwnedOrRepresentedForAccount');
        $patients->shouldNotReceive('resolveCaregiverDirectoryEntries');
        $references = Mockery::mock(ActiveLinkedPatientReferenceContract::class);
        $references->shouldNotReceive('paginateForCaregiverAccount');
        $references->shouldNotReceive('forCaregiverAccount');

        $result = $this->composer($patients, $references)->forAccount(0);

        $this->assertSame([], $result->ownedOrRepresented->entries);
        $this->assertSame([], $result->caregiverLinked->entries);
    }

    public function test_host_composer_uses_only_published_contracts_and_no_module_models_or_unbounded_reader(): void
    {
        $this->assertInstanceOf(PatientDirectoryReader::class, app(PatientDirectoryReadContract::class));
        $this->assertInstanceOf(ActiveLinkedPatientReferenceReader::class, app(ActiveLinkedPatientReferenceContract::class));

        $source = (string) file_get_contents(app_path('Application/PatientDirectory/PatientDirectoryComposer.php'));
        $this->assertStringNotContainsString('App\\Modules\\UserManagement\\Models', $source);
        $this->assertStringNotContainsString('App\\Modules\\CareNetwork\\Models', $source);
        $this->assertStringNotContainsString('DB::', $source);
        $this->assertStringNotContainsString('->forCaregiverAccount(', $source);
    }

    public function test_caregiver_section_dto_rejects_invalid_metadata_and_entries(): void
    {
        $entry = $this->entry(10, 'P-010', 'Patient');
        $invalidCases = [
            [[$entry], -1, 1, 20, 1],
            [[$entry], 1, 0, 20, 1],
            [[$entry], 1, 1, 0, 1],
            [[$entry], 1, 1, 101, 1],
            [[$entry], 21, 1, 20, 1],
            [[], 21, 3, 20, 2],
            [[4 => $entry], 1, 1, 20, 1],
            [[new \stdClass()], 1, 1, 20, 1],
            [[$this->entry(0, 'P-000', 'Invalid')], 1, 1, 20, 1],
            [[$entry], 0, 1, 20, 1],
        ];

        foreach ($invalidCases as [$entries, $total, $page, $perPage, $lastPage]) {
            try {
                new PaginatedCaregiverPatientDirectoryEntries($entries, $total, $page, $perPage, $lastPage);
                $this->fail('Invalid caregiver page metadata or entries should throw.');
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_caregiver_section_dto_accepts_empty_and_nonempty_pages(): void
    {
        $empty = new PaginatedCaregiverPatientDirectoryEntries([], 0, 1, 20, 1);
        $final = new PaginatedCaregiverPatientDirectoryEntries([$this->entry(21, 'P-021', 'Final')], 21, 2, 20, 2);

        $this->assertSame(1, $empty->lastPage);
        $this->assertSame(2, $final->currentPage);
        $this->assertSame(21, $final->total);
    }

    private function composer(PatientDirectoryReadContract $patients, ActiveLinkedPatientReferenceContract $references): PatientDirectoryComposer
    {
        return new PatientDirectoryComposer($patients, $references);
    }

    /** @param list<OwnedPatientDirectoryEntry> $entries */
    private function ownedPage(array $entries, int $total, int $page = 1, int $perPage = 20, ?int $lastPage = null): PaginatedOwnedPatientDirectoryEntries
    {
        return new PaginatedOwnedPatientDirectoryEntries($entries, $total, $page, $perPage, $lastPage ?? max(1, (int) ceil($total / $perPage)));
    }

    /** @param list<int> $ids */
    private function referencePage(array $ids, int $total, int $page, int $perPage, int $lastPage): PaginatedActiveLinkedPatientReferences
    {
        return new PaginatedActiveLinkedPatientReferences(
            array_map(static fn (int $id): ActiveLinkedPatientReference => new ActiveLinkedPatientReference($id), $ids),
            $total,
            $page,
            $perPage,
            $lastPage,
        );
    }

    private function ownedEntry(int $id, string $number, string $name): OwnedPatientDirectoryEntry
    {
        return new OwnedPatientDirectoryEntry($id, $number, $name, null, null, '2026-01-01');
    }

    private function entry(int $patientProfileId, string $patientNumber, string $fullName): PatientDirectoryEntry
    {
        return new PatientDirectoryEntry($patientProfileId, $patientNumber, $fullName);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
