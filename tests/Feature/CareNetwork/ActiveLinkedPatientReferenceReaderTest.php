<?php

namespace Tests\Feature\CareNetwork;

use App\Models\User;
use App\Modules\CareNetwork\Application\ActiveLinkedPatientReferenceReader;
use App\Modules\CareNetwork\Contracts\ActiveLinkedPatientReferenceContract;
use App\Modules\CareNetwork\Data\ActiveLinkedPatientReference;
use App\Modules\CareNetwork\Data\PaginatedActiveLinkedPatientReferences;
use App\Modules\CareNetwork\Domain\CareRelationshipStatus;
use App\Modules\CareNetwork\Domain\InvitationStatus;
use App\Modules\CareNetwork\Models\CareInvitation;
use App\Modules\CareNetwork\Models\CareRelationship;
use App\Modules\UserManagement\Application\PatientProfileManager;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MySqlIntegrationTestCase;
use InvalidArgumentException;

class ActiveLinkedPatientReferenceReaderTest extends MySqlIntegrationTestCase
{
    use RefreshDatabase;

    public function test_contract_resolves_and_returns_only_distinct_active_patient_references_for_the_caregiver(): void
    {
        $caregiver = User::factory()->create();
        $patient = $this->patient();
        $anotherPatient = $this->patient();
        $otherCaregiver = User::factory()->create();

        $this->relationship($patient, $caregiver, CareRelationshipStatus::Active);
        $this->relationship($patient, $caregiver, CareRelationshipStatus::Active);
        $this->relationship($anotherPatient, $caregiver, CareRelationshipStatus::Active);
        $this->relationship($this->patient(), $otherCaregiver, CareRelationshipStatus::Active);

        $reader = app(ActiveLinkedPatientReferenceContract::class);
        $references = $reader->forCaregiverAccount((int) $caregiver->id);

        $this->assertInstanceOf(ActiveLinkedPatientReferenceReader::class, $reader);
        $this->assertSame([(int) $patient->id, (int) $anotherPatient->id], array_map(
            static fn (ActiveLinkedPatientReference $reference): int => $reference->patientProfileId,
            $references,
        ));
        $this->assertContainsOnlyInstancesOf(ActiveLinkedPatientReference::class, $references);
        $this->assertSame(['patientProfileId' => (int) $patient->id], get_object_vars($references[0]));
    }

    public function test_pending_invitations_and_terminated_relationships_are_excluded(): void
    {
        $caregiver = User::factory()->create();
        $pendingPatient = $this->patient();
        $terminatedPatient = $this->patient();

        CareInvitation::query()->create([
            'patient_profile_id' => $pendingPatient->id,
            'inviter_user_id' => $pendingPatient->created_by_user_id,
            'invitee_user_id' => $caregiver->id,
            'request_direction' => 'invitation',
            'status' => InvitationStatus::Pending->value,
            'expires_at' => now()->addDay(),
        ]);
        $this->relationship($terminatedPatient, $caregiver, CareRelationshipStatus::Terminated);

        $this->assertSame([], app(ActiveLinkedPatientReferenceContract::class)
            ->forCaregiverAccount((int) $caregiver->id));
        $this->assertSame(1, CareInvitation::query()
            ->where('patient_profile_id', $pendingPatient->id)
            ->where('invitee_user_id', $caregiver->id)
            ->count());
    }

    public function test_no_relationships_or_an_invalid_caregiver_reference_returns_an_empty_collection(): void
    {
        $caregiver = User::factory()->create();
        $reader = app(ActiveLinkedPatientReferenceContract::class);

        $this->assertSame([], $reader->forCaregiverAccount((int) $caregiver->id));
        $this->assertSame([], $reader->forCaregiverAccount(0));
    }

    public function test_paginated_references_filter_active_relationships_and_isolate_caregiver(): void
    {
        $caregiver = User::factory()->create();
        $otherCaregiver = User::factory()->create();
        $active = $this->patient();
        $inactive = $this->patient();
        $other = $this->patient();
        $this->relationship($active, $caregiver, CareRelationshipStatus::Active);
        $this->relationship($active, $caregiver, CareRelationshipStatus::Active);
        $this->relationship($inactive, $caregiver, CareRelationshipStatus::Terminated);
        $this->relationship($other, $otherCaregiver, CareRelationshipStatus::Active);

        $page = app(ActiveLinkedPatientReferenceContract::class)
            ->paginateForCaregiverAccount((int) $caregiver->id);

        $this->assertSame(1, $page->total);
        $this->assertSame([(int) $active->id], array_map(static fn ($ref) => $ref->patientProfileId, $page->references));
    }

    public function test_paginated_references_cover_first_middle_last_and_out_of_range_pages_in_stable_order(): void
    {
        $caregiver = User::factory()->create();
        $patients = [];
        for ($i = 0; $i < 5; $i++) {
            $patients[] = $this->patient();
            $this->relationship($patients[$i], $caregiver, CareRelationshipStatus::Active);
        }
        $reader = app(ActiveLinkedPatientReferenceContract::class);
        $ids = array_map(static fn ($patient) => (int) $patient->id, $patients);
        sort($ids);

        $first = $reader->paginateForCaregiverAccount((int) $caregiver->id, 1, 2);
        $middle = $reader->paginateForCaregiverAccount((int) $caregiver->id, 2, 2);
        $last = $reader->paginateForCaregiverAccount((int) $caregiver->id, 3, 2);
        $beyond = $reader->paginateForCaregiverAccount((int) $caregiver->id, 4, 2);

        $this->assertSame(array_slice($ids, 0, 2), array_map(static fn ($ref) => $ref->patientProfileId, $first->references));
        $this->assertSame(array_slice($ids, 2, 2), array_map(static fn ($ref) => $ref->patientProfileId, $middle->references));
        $this->assertSame(array_slice($ids, 4, 2), array_map(static fn ($ref) => $ref->patientProfileId, $last->references));
        $this->assertSame([], $beyond->references);
        $this->assertSame(5, $beyond->total);
        $this->assertSame(3, $beyond->lastPage);
    }

    public function test_paginated_empty_and_invalid_inputs_have_consistent_metadata_and_clamping(): void
    {
        $caregiver = User::factory()->create();
        $reader = app(ActiveLinkedPatientReferenceContract::class);
        $empty = $reader->paginateForCaregiverAccount((int) $caregiver->id, 0, 0);
        $largeSize = $reader->paginateForCaregiverAccount((int) $caregiver->id, 1, 1000);
        $invalidAccount = $reader->paginateForCaregiverAccount(0, 1, 20);
        $hugePage = $reader->paginateForCaregiverAccount((int) $caregiver->id, PHP_INT_MAX, 100);

        $this->assertSame([[], 0, 1, 1, 1], [$empty->references, $empty->total, $empty->currentPage, $empty->perPage, $empty->lastPage]);
        $this->assertSame(100, $largeSize->perPage);
        $this->assertSame([], $invalidAccount->references);
        $this->assertSame(0, $invalidAccount->total);
        $this->assertSame([], $hugePage->references);
        $this->assertSame(PHP_INT_MAX, $hugePage->currentPage);
    }

    public function test_extreme_page_with_active_relationships_returns_empty_without_offset_overflow(): void
    {
        $caregiver = User::factory()->create();
        $patient = $this->patient();
        $anotherPatient = $this->patient();
        $this->relationship($patient, $caregiver, CareRelationshipStatus::Active);
        $this->relationship($patient, $caregiver, CareRelationshipStatus::Active);
        $this->relationship($anotherPatient, $caregiver, CareRelationshipStatus::Active);

        $result = app(ActiveLinkedPatientReferenceContract::class)
            ->paginateForCaregiverAccount((int) $caregiver->id, PHP_INT_MAX, 1);

        $this->assertSame([], $result->references);
        $this->assertSame(2, $result->total);
        $this->assertSame(PHP_INT_MAX, $result->currentPage);
        $this->assertSame(1, $result->perPage);
        $this->assertSame(2, $result->lastPage);
    }

    public function test_paginated_result_accepts_empty_nonempty_and_final_page_metadata(): void
    {
        $reference = new ActiveLinkedPatientReference(42);
        $empty = new PaginatedActiveLinkedPatientReferences([], 0, 1, 20, 1);
        $normal = new PaginatedActiveLinkedPatientReferences([$reference], 21, 1, 20, 2);
        $final = new PaginatedActiveLinkedPatientReferences([$reference], 21, 2, 20, 2);

        $this->assertSame([], $empty->references);
        $this->assertSame([$reference], $normal->references);
        $this->assertSame(2, $final->lastPage);
    }

    public function test_paginated_result_rejects_each_invalid_constructor_invariant(): void
    {
        $validReference = new ActiveLinkedPatientReference(42);
        $cases = [
            'negative total' => [[], -1, 1, 20, 1, 'The total reference count cannot be negative.'],
            'page below one' => [[], 0, 0, 20, 1, 'The current page must be at least 1.'],
            'page size below one' => [[], 0, 1, 0, 1, 'The page size must be between 1 and 100.'],
            'page size above one hundred' => [[], 0, 1, 101, 1, 'The page size must be between 1 and 100.'],
            'inconsistent last page' => [[], 21, 1, 20, 1, 'The last page must match the total and page size.'],
            'associative reference array' => [['ref' => $validReference], 1, 1, 20, 1, 'References must be a bounded list no larger than the page size.'],
            'wrong reference type' => [[new \stdClass], 1, 1, 20, 1, 'References must contain valid patient profile references.'],
            'nonpositive profile ID' => [[new ActiveLinkedPatientReference(0)], 1, 1, 20, 1, 'References must contain valid patient profile references.'],
            'too many references' => [array_fill(0, 2, $validReference), 1, 1, 1, 1, 'References must be a bounded list no larger than the page size.'],
        ];

        foreach ($cases as $scenario => [$references, $total, $page, $perPage, $lastPage, $message]) {
            try {
                new PaginatedActiveLinkedPatientReferences($references, $total, $page, $perPage, $lastPage);
                $this->fail("The DTO accepted the invalid {$scenario} state.");
            } catch (InvalidArgumentException $exception) {
                $this->assertSame($message, $exception->getMessage(), $scenario);
            }
        }
    }

    private function patient(): PatientProfile
    {
        $user = User::factory()->create();
        $profile = PersonalProfile::query()->create([
            'user_id' => $user->id,
            'full_name' => 'Linked patient',
            'date_of_birth' => '1990-01-01',
            'gender' => 'female',
            'profile_completion_status' => 'incomplete',
        ]);
        $roles = app(InitialRoleSelectionContract::class);
        $roles->replaceForProfile((int) $profile->id, ['patient']);
        DB::transaction(function () use ($profile, $roles): void {
            $locked = PersonalProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $locked->profile_completion_status = 'complete';
            $locked->role_selection_locked_at = now();
            $locked->save();
        });
        app(PatientProfileManager::class)->createForSelf((int) $user->id);

        return PatientProfile::query()->where('personal_profile_id', $profile->id)->firstOrFail();
    }

    private function relationship(PatientProfile $patient, User $caregiver, CareRelationshipStatus $status): CareRelationship
    {
        return CareRelationship::query()->create([
            'patient_profile_id' => $patient->id,
            'caregiver_user_id' => $caregiver->id,
            'status' => $status->value,
            'activated_at' => now(),
            'terminated_at' => $status === CareRelationshipStatus::Terminated ? now() : null,
        ]);
    }
}
