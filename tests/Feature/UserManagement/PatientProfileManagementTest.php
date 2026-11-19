<?php

namespace Tests\Feature\UserManagement;

use App\Models\User;
use App\Modules\UserManagement\Application\CaregiverProfileManager;
use App\Modules\UserManagement\Application\PatientNumberAllocator;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Domain\PatientNumberSequenceExhausted;
use App\Modules\UserManagement\Models\AuthorizedRepresentativeAssignment;
use App\Modules\UserManagement\Models\PatientNumberCounter;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class PatientProfileManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_eligible_user_can_explicitly_create_their_patient_profile_with_the_first_number(): void
    {
        $user = User::factory()->create();
        $personalProfile = $this->completeAccountProfile($user, 'patient');

        $this->actingAs($user)
            ->post(route('usermanagement.patients.store-self'))
            ->assertRedirect(route('usermanagement.patients.show', ['patientProfile' => 1]));

        $patient = PatientProfile::query()->firstOrFail();
        $this->assertSame($personalProfile->id, $patient->personal_profile_id);
        $this->assertSame($user->id, $patient->created_by_user_id);
        $this->assertSame('PAT-000001', $patient->patient_number);
        $this->assertNotNull($patient->created_at);
        $this->assertNotNull($patient->updated_at);
        $this->assertSame(1, (int) PatientNumberCounter::query()->where('sequence_name', 'patient')->value('last_issued_number'));
        $this->assertDatabaseHas('audit_logs', [
            'event_type' => 'usermanagement.patient_profile.created',
            'category' => 'general',
            'actor_id' => $user->id,
            'subject_type' => 'patient_profile',
            'subject_id' => (string) $patient->id,
        ]);
    }

    public function test_incomplete_personal_profile_cannot_create_a_patient_profile(): void
    {
        $user = User::factory()->create();
        $profile = PersonalProfile::query()->create([
            'user_id' => $user->id,
            'full_name' => 'Incomplete User',
            'profile_completion_status' => 'incomplete',
        ]);
        app(InitialRoleSelectionContract::class)->replaceForProfile((int) $profile->id, ['patient']);

        $this->actingAs($user)
            ->post(route('usermanagement.patients.store-self'))
            ->assertRedirect(route('usermanagement.profile.completion.show'));

        $this->assertDatabaseCount('patient_profiles', 0);
    }

    public function test_patient_search_rejects_malformed_array_input_without_throwing(): void
    {
        $user = User::factory()->create();
        $this->completeAccountProfile($user, 'patient');

        $this->actingAs($user)
            ->getJson('/api/v1/patient-profiles?q%5B%5D=unexpected')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('q');
    }

    public function test_missing_patient_role_is_rejected(): void
    {
        $user = User::factory()->create();
        $this->completeAccountProfile($user, 'caregiver');

        $this->actingAs($user)
            ->post(route('usermanagement.patients.store-self'))
            ->assertForbidden();

        $this->assertDatabaseCount('patient_profiles', 0);
        $this->assertSame(0, (int) PatientNumberCounter::query()->where('sequence_name', 'patient')->value('last_issued_number'));
    }

    public function test_duplicate_self_creation_returns_the_existing_profile_without_a_second_number(): void
    {
        $user = User::factory()->create();
        $this->completeAccountProfile($user, 'patient');

        $this->actingAs($user)->post(route('usermanagement.patients.store-self'));
        $first = PatientProfile::query()->firstOrFail();
        $this->actingAs($user)
            ->post(route('usermanagement.patients.store-self'))
            ->assertRedirect(route('usermanagement.patients.show', ['patientProfile' => $first->id]));

        $this->assertDatabaseCount('patient_profiles', 1);
        $this->assertSame('PAT-000001', $first->fresh()->patient_number);
        $this->assertSame(1, (int) PatientNumberCounter::query()->where('sequence_name', 'patient')->value('last_issued_number'));
    }

    public function test_qualified_caregiver_can_create_an_unlinked_patient_profile_for_another_person(): void
    {
        $creator = User::factory()->create();
        $creatorProfile = $this->completeAccountProfile($creator, 'caregiver');
        app(CaregiverProfileManager::class)->createForOwner((int) $creator->id);

        $this->actingAs($creator)->post(route('usermanagement.patients.store-other'), [
            'full_name' => 'Family Member',
            'date_of_birth' => '2014-04-12',
            'gender' => 'male',
            'created_by_user_id' => 999999,
        ])->assertRedirect();

        $patient = PatientProfile::query()->firstOrFail();
        $target = $patient->personalProfile;
        $this->assertNull($target->user_id);
        $this->assertSame('complete', $target->profile_completion_status);
        $this->assertSame('Family Member', $target->full_name);
        $this->assertSame($creator->id, $patient->created_by_user_id);
        $this->assertSame('PAT-000001', $patient->patient_number);
        $this->assertDatabaseMissing('personal_profile_role_selections', ['personal_profile_id' => $target->id]);
    }

    public function test_selected_caregiver_role_without_an_existing_caregiver_profile_is_rejected(): void
    {
        $creator = User::factory()->create();
        $this->completeAccountProfile($creator, 'caregiver');

        $this->actingAs($creator)->post(route('usermanagement.patients.store-other'), [
            'full_name' => 'Family Member',
            'date_of_birth' => '2014-04-12',
            'gender' => 'male',
        ])->assertForbidden();

        $this->assertDatabaseCount('patient_profiles', 0);
        $this->assertDatabaseCount('personal_profiles', 1);
        $this->assertSame(0, (int) PatientNumberCounter::query()->where('sequence_name', 'patient')->value('last_issued_number'));
    }

    public function test_incomplete_creator_is_rejected_before_another_person_profile_is_created(): void
    {
        $creator = User::factory()->create();
        PersonalProfile::query()->create([
            'user_id' => $creator->id,
            'profile_completion_status' => 'incomplete',
        ]);

        $this->actingAs($creator)->postJson('/api/v1/patient-profiles/others', [
            'full_name' => 'Family Member',
            'date_of_birth' => '2014-04-12',
            'gender' => 'female',
        ])->assertForbidden()->assertJsonPath('error', 'PROFILE_INCOMPLETE');

        $this->assertDatabaseCount('patient_profiles', 0);
    }

    public function test_current_representative_and_patient_account_owner_can_access_but_creator_attribution_cannot(): void
    {
        $creator = User::factory()->create();
        $other = User::factory()->create();
        $creatorProfile = $this->completeAccountProfile($creator, 'caregiver');
        app(CaregiverProfileManager::class)->createForOwner((int) $creator->id);

        $this->actingAs($creator)->post(route('usermanagement.patients.store-other'), [
            'full_name' => 'Linkable Person',
            'date_of_birth' => '1988-09-02',
            'gender' => 'female',
        ]);
        $patient = PatientProfile::query()->firstOrFail();
        $target = $patient->personalProfile;
        $target->user_id = $other->id;
        $target->save();

        $this->assertSame($creator->id, $patient->fresh()->created_by_user_id);
        $this->actingAs($creator)->get(route('usermanagement.patients.show', ['patientProfile' => $patient->id]))->assertOk();

        AuthorizedRepresentativeAssignment::query()
            ->where('patient_profile_id', $patient->id)
            ->delete();

        $this->actingAs($creator)
            ->get(route('usermanagement.patients.show', ['patientProfile' => $patient->id]))
            ->assertNotFound();
        $this->actingAs($creator)
            ->put(route('usermanagement.patients.update', ['patientProfile' => $patient->id]), ['full_name' => 'Unauthorized Change'])
            ->assertNotFound();
        $this->actingAs($creator)
            ->get(route('usermanagement.patients.index'))
            ->assertDontSee('Linkable Person');

        $this->actingAs($other)
            ->get(route('usermanagement.patients.show', ['patientProfile' => $patient->id]))
            ->assertOk();
    }

    public function test_patient_number_sequence_is_padded_unique_and_stops_at_the_maximum(): void
    {
        $allocator = app(PatientNumberAllocator::class);
        $this->assertSame('PAT-000001', $allocator->reserve());
        $this->assertSame('PAT-000002', $allocator->reserve());

        PatientNumberCounter::query()->where('sequence_name', 'patient')->update(['last_issued_number' => 999998]);
        $this->assertSame('PAT-999999', $allocator->reserve());

        try {
            $allocator->reserve();
            $this->fail('The exhausted patient-number sequence must refuse another number.');
        } catch (PatientNumberSequenceExhausted) {
            $this->assertSame(999999, (int) PatientNumberCounter::query()->where('sequence_name', 'patient')->value('last_issued_number'));
        }
    }

    public function test_committed_number_reservation_is_not_reused_after_profile_transaction_failure(): void
    {
        $allocator = app(PatientNumberAllocator::class);
        $this->assertSame('PAT-000001', $allocator->reserve());

        try {
            DB::transaction(static function (): never {
                throw new RuntimeException('simulated profile persistence failure');
            });
        } catch (RuntimeException) {
            // The independently reserved number remains consumed.
        }

        $this->assertSame('PAT-000002', $allocator->reserve());
    }

    public function test_exhausted_sequence_returns_a_controlled_api_error_without_creating_a_profile(): void
    {
        $user = User::factory()->create();
        $this->completeAccountProfile($user, 'patient');
        PatientNumberCounter::query()->where('sequence_name', 'patient')->update(['last_issued_number' => 999999]);

        $this->actingAs($user)->postJson('/api/v1/patient-profiles')
            ->assertStatus(503)
            ->assertJsonPath('error', 'PATIENT_NUMBER_SEQUENCE_EXHAUSTED');

        $this->assertDatabaseCount('patient_profiles', 0);
        $this->assertSame(999999, (int) PatientNumberCounter::query()->where('sequence_name', 'patient')->value('last_issued_number'));
    }

    public function test_wp05_eligibility_contract_runs_inside_the_profile_creation_transaction(): void
    {
        $user = User::factory()->create();
        $personalProfile = $this->completeAccountProfile($user, 'patient');
        $transactionLevelBeforeRequest = DB::transactionLevel();
        $contract = Mockery::mock(InitialRoleSelectionContract::class);
        $contract->shouldReceive('isEligibleForRoleProfile')
            ->twice()
            ->with((int) $personalProfile->id, 'patient')
            ->andReturnUsing(function () use ($transactionLevelBeforeRequest): bool {
                $this->assertGreaterThan($transactionLevelBeforeRequest, DB::transactionLevel());

                return true;
            });
        $contract->shouldNotReceive('replaceForProfile');
        $contract->shouldNotReceive('hasValidInitialSelectionForCompletion');
        $this->app->instance(InitialRoleSelectionContract::class, $contract);

        $this->actingAs($user)->post(route('usermanagement.patients.store-self'))->assertRedirect();
        $this->assertDatabaseCount('patient_profiles', 1);
    }

    public function test_creator_list_search_and_detail_are_creator_scoped_and_list_omits_contact_data(): void
    {
        $creator = User::factory()->create();
        $otherCreator = User::factory()->create();
        $this->completeAccountProfile($creator, 'patient');
        $this->completeAccountProfile($otherCreator, 'patient');

        $this->actingAs($creator)->post(route('usermanagement.patients.store-self'));
        $own = PatientProfile::query()->firstOrFail();
        $own->personalProfile->phoneNumbers()->create(['phone_number' => '+966500000001']);

        $this->actingAs($otherCreator)->post(route('usermanagement.patients.store-self'));
        $foreign = PatientProfile::query()->where('created_by_user_id', $otherCreator->id)->firstOrFail();

        $this->actingAs($creator)->getJson('/api/v1/patient-profiles?q=PAT-000001')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonMissingPath('data.0.personal_profile.address')
            ->assertJsonMissingPath('data.0.personal_profile.phone_numbers');
        $this->actingAs($creator)->getJson('/api/v1/patient-profiles/'.$foreign->id)->assertNotFound();
        $this->actingAs($creator)->getJson('/api/v1/patient-profiles/'.$own->id)
            ->assertOk()
            ->assertJsonPath('patient.personal_profile.phone_numbers.0.phone_number', '+966500000001');
    }

    private function completeAccountProfile(User $user, string $role): PersonalProfile
    {
        $profile = PersonalProfile::query()->create([
            'user_id' => $user->id,
            'full_name' => 'Test '.$role,
            'date_of_birth' => '1990-01-01',
            'gender' => 'female',
            'profile_completion_status' => 'incomplete',
        ]);
        $contract = app(InitialRoleSelectionContract::class);
        $contract->replaceForProfile((int) $profile->id, [$role]);

        DB::transaction(function () use ($profile, $contract): void {
            $locked = PersonalProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $this->assertTrue($contract->hasValidInitialSelectionForCompletion((int) $locked->id));
            $locked->profile_completion_status = 'complete';
            $locked->save();
        });

        return $profile->fresh();
    }
}
