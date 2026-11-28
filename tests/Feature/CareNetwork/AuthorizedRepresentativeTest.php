<?php

namespace Tests\Feature\CareNetwork;

use App\Models\User;
use App\Modules\CareNetwork\Contracts\AuthorizedRepresentativeCheckContract;
use App\Modules\UserManagement\Application\CaregiverProfileManager;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Events\PatientProfileCreatedOnBehalf;
use App\Modules\UserManagement\Listeners\AssignAuthorizedRepresentative;
use App\Modules\UserManagement\Models\AuthorizedRepresentativeAssignment;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Mockery;
use RuntimeException;
use Tests\Support\MySqlIntegrationTestCase;

class AuthorizedRepresentativeTest extends MySqlIntegrationTestCase
{
    use RefreshDatabase;

    public function test_proxy_profile_creation_assigns_and_audits_the_authenticated_creator(): void
    {
        [$creator] = $this->eligibleCaregiver();

        $this->actingAs($creator)->post(route('usermanagement.patients.store-other'), [
            'full_name' => 'Family Member',
            'date_of_birth' => '1950-02-03',
            'gender' => 'female',
            'representative_user_id' => 999999,
        ])->assertRedirect();

        $patient = PatientProfile::query()->firstOrFail();
        $assignment = AuthorizedRepresentativeAssignment::query()->firstOrFail();
        $this->assertSame($patient->id, $assignment->patient_profile_id);
        $this->assertSame($creator->id, $assignment->representative_user_id);
        $this->assertSame($creator->id, $assignment->assigned_by_user_id);
        $this->assertNotNull($assignment->assigned_at);
        $this->assertDatabaseHas('audit_logs', [
            'event_type' => 'usermanagement.authorized_representative.assigned',
            'actor_id' => $creator->id,
            'subject_type' => 'authorized_representative_assignment',
            'subject_id' => (string) $assignment->id,
        ]);
    }

    public function test_self_created_patient_profile_has_no_representative_assignment(): void
    {
        $patient = User::factory()->create();
        $this->completeProfile($patient, 'patient');

        $this->actingAs($patient)->post(route('usermanagement.patients.store-self'))->assertRedirect();

        $this->assertDatabaseCount('authorized_representative_assignments', 0);
    }

    public function test_assignment_listener_runs_inside_patient_creation_transaction_and_failure_rolls_back_profiles(): void
    {
        [$creator] = $this->eligibleCaregiver();
        $levelBeforeRequest = DB::transactionLevel();
        $listener = Mockery::mock(AssignAuthorizedRepresentative::class);
        $listener->shouldReceive('handle')->once()->andReturnUsing(function () use ($levelBeforeRequest): never {
            $this->assertGreaterThan($levelBeforeRequest, DB::transactionLevel());
            throw new RuntimeException('assignment persistence failed');
        });
        $this->app->instance(AssignAuthorizedRepresentative::class, $listener);
        $this->withoutExceptionHandling();

        try {
            $this->actingAs($creator)->post(route('usermanagement.patients.store-other'), [
                'full_name' => 'Family Member',
                'date_of_birth' => '1950-02-03',
                'gender' => 'female',
            ]);
            $this->fail('Expected representative assignment failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('assignment persistence failed', $exception->getMessage());
        }

        $this->assertDatabaseCount('patient_profiles', 0);
        $this->assertDatabaseCount('authorized_representative_assignments', 0);
        $this->assertDatabaseCount('personal_profiles', 1);
    }

    public function test_representative_authority_is_authenticated_active_and_patient_scoped(): void
    {
        [$representative] = $this->eligibleCaregiver();
        $other = User::factory()->create();
        $selfPatient = User::factory()->create();
        $this->completeProfile($selfPatient, 'patient');
        $this->actingAs($selfPatient)->post(route('usermanagement.patients.store-self'));
        $patientId = (int) PatientProfile::query()->value('id');

        AuthorizedRepresentativeAssignment::query()->create([
            'patient_profile_id' => $patientId,
            'representative_user_id' => $representative->id,
            'assigned_by_user_id' => $representative->id,
            'assigned_at' => now(),
        ]);

        $checker = app(AuthorizedRepresentativeCheckContract::class);
        $this->actingAs($representative);
        $this->assertTrue($checker->allows($representative, $patientId));
        $this->assertFalse($checker->allows($representative, $patientId + 100));
        $this->assertFalse($checker->allows($other, $patientId));

        $representative->forceFill(['status' => 'suspended'])->save();
        $this->assertFalse($checker->allows($representative, $patientId));
    }

    public function test_unique_patient_constraint_prevents_a_second_representative_assignment(): void
    {
        [$representative] = $this->eligibleCaregiver();
        $patient = $this->createSelfPatient();

        AuthorizedRepresentativeAssignment::query()->create([
            'patient_profile_id' => $patient->id,
            'representative_user_id' => $representative->id,
            'assigned_by_user_id' => $representative->id,
            'assigned_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        AuthorizedRepresentativeAssignment::query()->create([
            'patient_profile_id' => $patient->id,
            'representative_user_id' => User::factory()->create()->id,
            'assigned_by_user_id' => $representative->id,
            'assigned_at' => now(),
        ]);
    }

    public function test_replaying_assignment_for_same_creator_is_idempotent_but_other_creator_is_rejected(): void
    {
        [$representative] = $this->eligibleCaregiver();
        $patient = $this->createSelfPatient();
        AuthorizedRepresentativeAssignment::query()->create([
            'patient_profile_id' => $patient->id,
            'representative_user_id' => $representative->id,
            'assigned_by_user_id' => $representative->id,
            'assigned_at' => now(),
        ]);

        app(AssignAuthorizedRepresentative::class)->handle(new PatientProfileCreatedOnBehalf(
            patientProfileId: (int) $patient->id,
            creatorUserId: (int) $representative->id,
        ));
        $this->assertDatabaseCount('authorized_representative_assignments', 1);

        try {
            app(AssignAuthorizedRepresentative::class)->handle(new PatientProfileCreatedOnBehalf(
                patientProfileId: (int) $patient->id,
                creatorUserId: (int) User::factory()->create()->id,
            ));
            $this->fail('A different representative must be rejected.');
        } catch (LogicException $exception) {
            $this->assertSame('A patient profile already has a different Authorized Representative.', $exception->getMessage());
        }

        $this->assertDatabaseCount('authorized_representative_assignments', 1);
    }

    public function test_global_caregiver_eligibility_without_assignment_does_not_grant_representative_authority(): void
    {
        [$caregiver] = $this->eligibleCaregiver();
        $patient = $this->createSelfPatient();

        $this->actingAs($caregiver);
        $this->assertFalse(app(AuthorizedRepresentativeCheckContract::class)->allows($caregiver, (int) $patient->id));
    }

    /** @return array{User, PersonalProfile} */
    private function eligibleCaregiver(): array
    {
        $user = User::factory()->create();
        $profile = $this->completeProfile($user, 'caregiver');
        app(CaregiverProfileManager::class)->createForOwner((int) $user->id);

        return [$user, $profile];
    }

    private function createSelfPatient(): PatientProfile
    {
        $user = User::factory()->create();
        $this->completeProfile($user, 'patient');
        $this->actingAs($user)->post(route('usermanagement.patients.store-self'));

        return PatientProfile::query()->where('created_by_user_id', $user->id)->firstOrFail();
    }

    private function completeProfile(User $user, string $role): PersonalProfile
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
