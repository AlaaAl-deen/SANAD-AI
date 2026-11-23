<?php

namespace Tests\Feature\UserManagement;

use App\Modules\UserManagement\Contracts\PatientDirectoryReadContract;
use App\Modules\UserManagement\Data\PatientDirectoryEntry;
use App\Modules\UserManagement\Data\OwnedPatientDirectoryEntry;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use App\Modules\UserManagement\Models\AuthorizedRepresentativeAssignment;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\MySqlIntegrationTestCase;

class PatientDirectoryIdentityResolutionTest extends MySqlIntegrationTestCase
{
    use RefreshDatabase;

    public function test_it_resolves_a_single_patient_profile_with_only_approved_identity_fields(): void
    {
        $patient = $this->patient('Single patient');

        $entries = app(PatientDirectoryReadContract::class)->resolvePatientProfileIds([(int) $patient->id]);

        $this->assertCount(1, $entries);
        $this->assertSame((int) $patient->id, $entries[0]->patientProfileId);
        $this->assertSame('PAT-'.$patient->id, $entries[0]->patientNumber);
        $this->assertSame('Single patient', $entries[0]->fullName);
        $this->assertSame(['patientProfileId', 'patientNumber', 'fullName'], array_keys(get_object_vars($entries[0])));
    }

    public function test_it_resolves_only_minimal_identity_fields_in_original_order_without_duplicates(): void
    {
        $first = $this->patient('First');
        $second = $this->patient('Second');
        $input = [(int) $second->id, (int) $first->id, (int) $second->id];
        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void { $queries[] = $query->sql; });

        $entries = app(PatientDirectoryReadContract::class)->resolvePatientProfileIds($input);

        $this->assertSame([(int) $second->id, (int) $first->id], array_map(static fn ($entry) => $entry->patientProfileId, $entries));
        $this->assertSame(['patientProfileId', 'patientNumber', 'fullName'], array_keys(get_object_vars($entries[0])));
        $this->assertSame('PAT-'.$second->id, $entries[0]->patientNumber);
        $this->assertSame('Second', $entries[0]->fullName);
        $this->assertCount(1, array_filter($queries, static fn (string $sql): bool => str_contains(strtolower($sql), 'from `patient_profiles`')));
    }

    public function test_empty_invalid_missing_and_mixed_ids_are_handled_safely(): void
    {
        $existing = $this->patient('Existing');
        $reader = app(PatientDirectoryReadContract::class);

        $this->assertSame([], $reader->resolvePatientProfileIds([]));
        $this->assertSame([], $reader->resolvePatientProfileIds([0, -1, '1', 1.5, null]));
        $this->assertSame([], $reader->resolvePatientProfileIds([true]));
        $this->assertSame([], $reader->resolvePatientProfileIds([false]));
        $mixed = $reader->resolvePatientProfileIds([99999999, (int) $existing->id]);
        $this->assertSame([(int) $existing->id], array_map(static fn ($entry) => $entry->patientProfileId, $mixed));
    }

    public function test_empty_and_invalid_inputs_do_not_execute_an_identity_query(): void
    {
        $identityQueries = [];
        DB::listen(function (QueryExecuted $query) use (&$identityQueries): void {
            if ($this->isIdentityResolutionQuery($query->sql)) {
                $identityQueries[] = $query->sql;
            }
        });

        $reader = app(PatientDirectoryReadContract::class);
        $emptyResult = $reader->resolvePatientProfileIds([]);
        $emptyInputQueryCount = count($identityQueries);
        $invalidResult = $reader->resolvePatientProfileIds([0, -1, '12', 1.5, true, false, null]);

        $this->assertSame([], $emptyResult);
        $this->assertSame(0, $emptyInputQueryCount);
        $this->assertSame([], $invalidResult);
        $this->assertCount(0, $identityQueries);
    }

    public function test_distinct_valid_input_limit_is_enforced_after_normalization(): void
    {
        $reader = app(PatientDirectoryReadContract::class);
        $exactLimit = $reader->resolvePatientProfileIds(array_merge(range(1, 100), range(1, 20)));
        $this->assertSame([], $exactLimit);

        try {
            $reader->resolvePatientProfileIds(range(1, 101));
            $this->fail('More than 100 distinct valid IDs should be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('At most 100 distinct patient profile IDs may be resolved at once.', $exception->getMessage());
        }
    }

    public function test_owned_and_represented_profiles_are_paginated_searched_and_ordered(): void
    {
        $account = User::factory()->create();
        $other = User::factory()->create();
        $represented = $this->patient('Alpha represented', null);
        AuthorizedRepresentativeAssignment::query()->create([
            'patient_profile_id' => $represented->id,
            'representative_user_id' => $account->id,
            'assigned_by_user_id' => $account->id,
            'assigned_at' => now(),
        ]);
        $ownedMiddle = $this->patient('Beta represented', null);
        AuthorizedRepresentativeAssignment::query()->create([
            'patient_profile_id' => $ownedMiddle->id,
            'representative_user_id' => $account->id,
            'assigned_by_user_id' => $account->id,
            'assigned_at' => now(),
        ]);
        $ownedLast = $this->patient('Zeta owned', $account->id);
        $this->patient('Unrelated', $other->id);

        $reader = app(PatientDirectoryReadContract::class);
        $first = $reader->paginateOwnedOrRepresentedForAccount((int) $account->id, null, 1, 1);
        $middle = $reader->paginateOwnedOrRepresentedForAccount((int) $account->id, null, 2, 1);
        $last = $reader->paginateOwnedOrRepresentedForAccount((int) $account->id, null, 3, 1);
        $byName = $reader->paginateOwnedOrRepresentedForAccount((int) $account->id, 'Alpha', 1, 20);
        $byNumber = $reader->paginateOwnedOrRepresentedForAccount((int) $account->id, $ownedLast->patient_number, 1, 20);
        $outOfRange = $reader->paginateOwnedOrRepresentedForAccount((int) $account->id, null, PHP_INT_MAX, 1);

        $this->assertSame(3, $first->total);
        $this->assertSame(3, $first->lastPage);
        $this->assertSame(1, $first->currentPage);
        $this->assertSame([$represented->id], array_map(static fn ($entry) => $entry->patientProfileId, $first->entries));
        $this->assertSame([$ownedMiddle->id], array_map(static fn ($entry) => $entry->patientProfileId, $middle->entries));
        $this->assertSame([$ownedLast->id], array_map(static fn ($entry) => $entry->patientProfileId, $last->entries));
        $this->assertSame('1990-01-01', $first->entries[0]->dateOfBirth);
        $this->assertSame('female', $first->entries[0]->gender);
        $this->assertNotSame('', $first->entries[0]->createdAt);
        $this->assertContainsOnlyInstancesOf(OwnedPatientDirectoryEntry::class, $first->entries);
        $this->assertSame([$represented->id], array_map(static fn ($entry) => $entry->patientProfileId, $byName->entries));
        $this->assertSame([$ownedLast->id], array_map(static fn ($entry) => $entry->patientProfileId, $byNumber->entries));
        $this->assertSame(3, $outOfRange->currentPage);
        $this->assertSame(3, $outOfRange->lastPage);
        $this->assertSame([$ownedLast->id], array_map(static fn ($entry) => $entry->patientProfileId, $outOfRange->entries));
    }

    public function test_owned_pagination_normalizes_out_of_range_and_extreme_pages_to_the_last_page(): void
    {
        $account = User::factory()->create();
        $first = $this->patient('First owned', $account->id);
        $second = $this->patient('Second owned', $account->id);
        $third = $this->patient('Third owned', $account->id);
        $reader = app(PatientDirectoryReadContract::class);

        $page99 = $reader->paginateOwnedOrRepresentedForAccount((int) $account->id, null, 99, 2);
        $extreme = $reader->paginateOwnedOrRepresentedForAccount((int) $account->id, null, PHP_INT_MAX, 2);

        foreach ([$page99, $extreme] as $result) {
            $this->assertSame(3, $result->total);
            $this->assertSame(2, $result->currentPage);
            $this->assertSame(2, $result->lastPage);
            $this->assertSame([$third->id], array_map(static fn ($entry) => $entry->patientProfileId, $result->entries));
        }
        $this->assertSame([$first->id, $second->id], array_map(
            static fn ($entry) => $entry->patientProfileId,
            $reader->paginateOwnedOrRepresentedForAccount((int) $account->id, null, 1, 2)->entries,
        ));
    }

    public function test_owned_pagination_normalizes_empty_results_to_page_one(): void
    {
        $account = User::factory()->create();
        $result = app(PatientDirectoryReadContract::class)->paginateOwnedOrRepresentedForAccount(
            (int) $account->id,
            null,
            PHP_INT_MAX,
        );

        $this->assertSame([], $result->entries);
        $this->assertSame(0, $result->total);
        $this->assertSame(1, $result->currentPage);
        $this->assertSame(20, $result->perPage);
        $this->assertSame(1, $result->lastPage);
    }

    public function test_search_filtered_count_and_page_queries_share_filters_and_normalize_page(): void
    {
        $account = User::factory()->create();
        $first = $this->patient('Alpha first', $account->id);
        $last = $this->patient('Alpha last', $account->id);
        $this->patient('Beta unrelated search', $account->id);
        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'from `patient_profiles` inner join `personal_profiles` as `patient_personal_profiles`')
                && (str_starts_with($sql, 'select count(') || str_starts_with($sql, 'select `patient_profiles`.*'))) {
                $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
            }
        });

        $result = app(PatientDirectoryReadContract::class)->paginateOwnedOrRepresentedForAccount(
            (int) $account->id,
            'Alpha',
            99,
            1,
        );

        $this->assertSame(2, $result->total);
        $this->assertSame(2, $result->lastPage);
        $this->assertSame(2, $result->currentPage);
        $this->assertSame([$last->id], array_map(static fn ($entry) => $entry->patientProfileId, $result->entries));
        $this->assertCount(2, $queries);
        $countWhere = preg_split('/ where /i', $queries[0]['sql'], 2)[1] ?? '';
        $pageWhere = preg_split('/ where /i', $queries[1]['sql'], 2)[1] ?? '';
        $pageWhere = preg_replace('/ order by .*$/i', '', $pageWhere);
        $this->assertSame($countWhere, $pageWhere);
        $this->assertSame($queries[0]['bindings'], $queries[1]['bindings']);
        $this->assertStringContainsString('%Alpha%', implode('|', $queries[0]['bindings']));
    }

    public function test_owned_pagination_normalizes_page_size_and_returns_consistent_empty_metadata(): void
    {
        $reader = app(PatientDirectoryReadContract::class);
        $empty = $reader->paginateOwnedOrRepresentedForAccount(0, null, 0, 0);
        $clampedPageSize = $reader->paginateOwnedOrRepresentedForAccount(1, null, 0, 101);

        $this->assertSame([], $empty->entries);
        $this->assertSame(0, $empty->total);
        $this->assertSame(1, $empty->currentPage);
        $this->assertSame(1, $empty->perPage);
        $this->assertSame(1, $empty->lastPage);
        $this->assertSame(100, $clampedPageSize->perPage);
        $this->assertSame(1, $clampedPageSize->currentPage);
        $this->assertSame([], $clampedPageSize->entries);
    }

    public function test_caregiver_resolution_preserves_candidates_and_excludes_owned_or_represented_profiles(): void
    {
        $account = User::factory()->create();
        $other = User::factory()->create();
        $eligible = $this->patient('Caregiver visible', $other->id);
        $owned = $this->patient('Owned profile', $account->id);
        $represented = $this->patient('Represented profile', null);
        AuthorizedRepresentativeAssignment::query()->create([
            'patient_profile_id' => $represented->id,
            'representative_user_id' => $account->id,
            'assigned_by_user_id' => $account->id,
            'assigned_at' => now(),
        ]);

        $entries = app(PatientDirectoryReadContract::class)->resolveCaregiverDirectoryEntries((int) $account->id, [
            (int) $eligible->id,
            (int) $owned->id,
            (int) $eligible->id,
            99999999,
            (int) $represented->id,
        ]);

        $this->assertSame([(int) $eligible->id], array_map(static fn ($entry) => $entry->patientProfileId, $entries));
        $this->assertSame('PAT-'.$eligible->personal_profile_id, $entries[0]->patientNumber);
        $this->assertSame('Caregiver visible', $entries[0]->fullName);
        $this->assertSame(['patientProfileId', 'patientNumber', 'fullName'], array_keys(get_object_vars($entries[0])));
    }

    public function test_caregiver_resolution_filters_invalid_ids_skips_empty_queries_and_enforces_distinct_limit(): void
    {
        $account = User::factory()->create();
        $identityQueries = [];
        DB::listen(function (QueryExecuted $query) use (&$identityQueries): void {
            if ($this->isIdentityResolutionQuery($query->sql)) {
                $identityQueries[] = $query->sql;
            }
        });
        $reader = app(PatientDirectoryReadContract::class);

        $this->assertSame([], $reader->resolveCaregiverDirectoryEntries((int) $account->id, []));
        $this->assertSame([], $reader->resolveCaregiverDirectoryEntries((int) $account->id, [0, -1, '1', 1.5, true, false, null]));
        $this->assertCount(0, $identityQueries);
        $this->assertSame([], $reader->resolveCaregiverDirectoryEntries((int) $account->id, array_merge(range(1, 100), range(1, 20))));

        try {
            $reader->resolveCaregiverDirectoryEntries((int) $account->id, range(1, 101));
            $this->fail('More than 100 distinct valid IDs should be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('At most 100 distinct patient profile IDs may be resolved at once.', $exception->getMessage());
        }
    }

    private function patient(string $name, ?int $ownerId = null): PatientProfile
    {
        $creator = User::factory()->create();
        $personal = PersonalProfile::query()->create([
            'user_id' => $ownerId,
            'full_name' => $name,
            'date_of_birth' => '1990-01-01',
            'gender' => 'female',
            'profile_completion_status' => 'complete',
        ]);

        return PatientProfile::query()->create([
            'personal_profile_id' => $personal->id,
            'patient_number' => 'PAT-'.$personal->id,
            'created_by_user_id' => $creator->getKey(),
        ]);
    }

    private function isIdentityResolutionQuery(string $sql): bool
    {
        $sql = strtolower($sql);

        return str_contains($sql, 'from `patient_profiles`')
            && str_contains($sql, 'join `personal_profiles`');
    }
}
