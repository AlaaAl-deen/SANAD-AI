<?php

namespace Tests\Feature\CareNetwork;

use App\Models\User;
use App\Modules\CareNetwork\Application\CareRelationshipAccessChecker;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\CareRelationshipStatus;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\CareNetwork\Models\CareInvitation;
use App\Modules\CareNetwork\Models\CareRelationship;
use App\Modules\CareNetwork\Models\CareRelationshipPermission;
use App\Modules\CareNetwork\Listeners\AssignPrimaryCaregiverRelationship;
use App\Modules\Identity\Contracts\AccountDirectoryContract;
use App\Modules\Identity\Contracts\ActiveAccountContract;
use App\Modules\UserManagement\Application\CaregiverProfileManager;
use App\Modules\UserManagement\Application\PatientProfileManager;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Contracts\PatientAuthorizationProfileContract;
use App\Modules\UserManagement\Events\PatientProfileCreatedOnBehalf;
use App\Modules\UserManagement\Models\AuthorizedRepresentativeAssignment;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Support\MySqlIntegrationTestCase;

class CareRelationshipAccessAuthorizationTest extends MySqlIntegrationTestCase
{
    use RefreshDatabase;

    public function test_active_patient_can_access_only_their_own_profile_without_a_relationship(): void
    {
        [$patient, $patientProfile] = $this->patient();
        [, $otherPatientProfile] = $this->patient();
        $access = app(PatientDataAccessContract::class);

        $this->actingAs($patient);
        $this->assertTrue($access->allowsPatientSelfAccess($patient, (int) $patientProfile->id));
        $this->assertFalse($access->allowsPatientSelfAccess($patient, (int) $otherPatientProfile->id));
        $this->assertSame(0, CareRelationship::query()->count());
    }

    public function test_inactive_patient_is_denied_self_access(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $patient->forceFill(['status' => 'inactive'])->save();
        $this->actingAs($patient);

        $this->assertFalse(app(PatientDataAccessContract::class)->allowsPatientSelfAccess($patient, (int) $patientProfile->id));
    }

    public function test_patient_without_account_is_eligible_through_current_active_representative(): void
    {
        $representative = $this->caregiver();
        $patientProfile = $this->patientCreatedOnBehalf($representative);
        $caregiver = $this->caregiver();
        $this->relationship($patientProfile, $caregiver, [PermissionGroup::HealthDataView->value]);
        $profiles = app(PatientAuthorizationProfileContract::class);

        $this->assertNull($profiles->patientSummary((int) $patientProfile->id)?->accountOwnerId);
        $this->assertSame((int) $representative->id, $profiles->currentAuthorizedRepresentativeAccountId((int) $patientProfile->id));
        $this->assertContains((int) $patientProfile->id, $profiles->patientProfileIdsForRepresentative((int) $representative->id));

        $this->actingAs($caregiver);
        $this->assertTrue(app(PatientDataAccessContract::class)->allowsCaregiverPermission(
            $caregiver,
            (int) $patientProfile->id,
            PermissionGroup::HealthDataView,
        ));
    }

    public function test_inactive_independent_patient_account_is_not_overridden_by_active_representative(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $representative = $this->caregiver();
        AuthorizedRepresentativeAssignment::query()->create([
            'patient_profile_id' => $patientProfile->id,
            'representative_user_id' => $representative->id,
            'assigned_by_user_id' => $representative->id,
            'assigned_at' => now(),
        ]);
        $caregiver = $this->caregiver();
        $this->relationship($patientProfile, $caregiver, [PermissionGroup::HealthDataView->value]);
        $patient->forceFill(['status' => 'inactive'])->save();
        $this->actingAs($caregiver);

        $this->assertSame((int) $patient->id, app(PatientAuthorizationProfileContract::class)
            ->patientSummary((int) $patientProfile->id)?->accountOwnerId);
        $this->assertFalse(app(PatientDataAccessContract::class)->allowsCaregiverPermission(
            $caregiver,
            (int) $patientProfile->id,
            PermissionGroup::HealthDataView,
        ));
    }

    public function test_accountless_patient_without_current_representative_is_denied(): void
    {
        $creator = $this->caregiver();
        $patientProfile = $this->patientCreatedOnBehalf($creator);
        AuthorizedRepresentativeAssignment::query()->where('patient_profile_id', $patientProfile->id)->delete();
        $caregiver = $this->caregiver();
        $this->relationship($patientProfile, $caregiver, [PermissionGroup::HealthDataView->value]);
        $this->actingAs($caregiver);

        $this->assertNull(app(PatientAuthorizationProfileContract::class)
            ->currentAuthorizedRepresentativeAccountId((int) $patientProfile->id));
        $this->assertFalse(app(PatientDataAccessContract::class)->allowsCaregiverPermission(
            $caregiver,
            (int) $patientProfile->id,
            PermissionGroup::HealthDataView,
        ));
    }

    public function test_revoked_former_representative_and_profile_creator_do_not_remain_eligibility_basis(): void
    {
        $creator = $this->caregiver();
        $patientProfile = $this->patientCreatedOnBehalf($creator);
        $currentRepresentative = $this->caregiver();
        AuthorizedRepresentativeAssignment::query()->where('patient_profile_id', $patientProfile->id)
            ->update(['representative_user_id' => $currentRepresentative->id]);
        $caregiver = $this->caregiver();
        $this->relationship($patientProfile, $caregiver, [PermissionGroup::HealthDataView->value]);
        $profiles = app(PatientAuthorizationProfileContract::class);

        $this->assertSame((int) $currentRepresentative->id, $profiles->currentAuthorizedRepresentativeAccountId((int) $patientProfile->id));
        $this->actingAs($caregiver);
        $this->assertTrue(app(PatientDataAccessContract::class)->allowsCaregiverPermission(
            $caregiver,
            (int) $patientProfile->id,
            PermissionGroup::HealthDataView,
        ));

        AuthorizedRepresentativeAssignment::query()->where('patient_profile_id', $patientProfile->id)->delete();
        $this->assertFalse(app(PatientDataAccessContract::class)->allowsCaregiverPermission(
            $caregiver,
            (int) $patientProfile->id,
            PermissionGroup::HealthDataView,
        ));
        $this->assertSame([], $profiles->patientProfileIdsForRepresentative((int) $creator->id));
    }

    public function test_inactive_current_representative_is_not_an_eligibility_basis(): void
    {
        $representative = $this->caregiver();
        $patientProfile = $this->patientCreatedOnBehalf($representative);
        $caregiver = $this->caregiver();
        $this->relationship($patientProfile, $caregiver, [PermissionGroup::HealthDataView->value]);
        $representative->forceFill(['status' => 'inactive'])->save();
        $this->actingAs($caregiver);

        $this->assertFalse(app(PatientDataAccessContract::class)->allowsCaregiverPermission(
            $caregiver,
            (int) $patientProfile->id,
            PermissionGroup::HealthDataView,
        ));
    }

    public function test_accountless_patient_still_requires_relationship_and_exact_permission(): void
    {
        $representative = $this->caregiver();
        $patientProfile = $this->patientCreatedOnBehalf($representative);
        $caregiver = $this->caregiver();
        $access = app(PatientDataAccessContract::class);
        $this->actingAs($caregiver);

        $this->assertFalse($access->allowsCaregiverPermission($caregiver, (int) $patientProfile->id, PermissionGroup::HealthDataView));
        $relationship = $this->relationship($patientProfile, $caregiver, [PermissionGroup::HealthDataRecord->value]);
        $this->assertFalse($access->allowsCaregiverPermission($caregiver, (int) $patientProfile->id, PermissionGroup::HealthDataView));
        $this->assertTrue($access->allowsCaregiverPermission($caregiver, (int) $patientProfile->id, PermissionGroup::HealthDataRecord));

        $relationship->forceFill(['status' => CareRelationshipStatus::Terminated->value])->save();
        $this->assertFalse($access->allowsCaregiverPermission($caregiver, (int) $patientProfile->id, PermissionGroup::HealthDataRecord));
    }

    public function test_missing_or_unverifiable_profile_and_representative_data_fail_closed(): void
    {
        $representative = $this->caregiver();
        $patientProfile = $this->patientCreatedOnBehalf($representative);
        $caregiver = $this->caregiver();
        $this->relationship($patientProfile, $caregiver, [PermissionGroup::HealthDataView->value]);
        $this->actingAs($caregiver);
        $access = app(PatientDataAccessContract::class);

        $this->assertFalse($access->allowsCaregiverPermission($caregiver, PHP_INT_MAX, PermissionGroup::HealthDataView));

        $realProfiles = app(PatientAuthorizationProfileContract::class);
        $profiles = Mockery::mock(PatientAuthorizationProfileContract::class);
        $profiles->shouldReceive('eligibleCaregiverSummary')->once()->with((int) $caregiver->id)
            ->andReturn($realProfiles->eligibleCaregiverSummary((int) $caregiver->id));
        $profiles->shouldReceive('patientSummary')->once()->with((int) $patientProfile->id)
            ->andReturn($realProfiles->patientSummary((int) $patientProfile->id));
        $profiles->shouldReceive('currentAuthorizedRepresentativeAccountId')->once()
            ->with((int) $patientProfile->id)->andThrow(new \RuntimeException('Representative lookup unavailable.'));
        $this->app->instance(PatientAuthorizationProfileContract::class, $profiles);

        $this->assertFalse(app(PatientDataAccessContract::class)->allowsCaregiverPermission(
            $caregiver,
            (int) $patientProfile->id,
            PermissionGroup::HealthDataView,
        ));

        $unknownAssociation = Mockery::mock(PatientAuthorizationProfileContract::class);
        $unknownAssociation->shouldReceive('eligibleCaregiverSummary')->once()->with((int) $caregiver->id)
            ->andReturn($realProfiles->eligibleCaregiverSummary((int) $caregiver->id));
        $unknownAssociation->shouldReceive('patientSummary')->once()
            ->with((int) $patientProfile->id)->andThrow(new \RuntimeException('Patient account association unavailable.'));
        $this->app->instance(PatientAuthorizationProfileContract::class, $unknownAssociation);

        $this->assertFalse(app(PatientDataAccessContract::class)->allowsCaregiverPermission(
            $caregiver,
            (int) $patientProfile->id,
            PermissionGroup::HealthDataView,
        ));
    }

    public function test_active_caregiver_needs_an_active_relationship_and_each_exact_health_permission(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $caregiver = $this->caregiver();
        $relationship = $this->relationship($patientProfile, $caregiver, [
            PermissionGroup::HealthDataView->value,
            PermissionGroup::HealthDataRecord->value,
        ]);
        $access = app(PatientDataAccessContract::class);

        $this->actingAs($caregiver);
        $this->assertTrue($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::HealthDataView->value));
        $this->assertTrue($access->allowsCaregiverPermission($caregiver, (int) $patientProfile->id, PermissionGroup::HealthDataView));
        $this->assertTrue($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::HealthDataRecord->value));
        $this->assertFalse($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::MedicationsManage->value));

        CareRelationshipPermission::query()->where('care_relationship_id', $relationship->id)->delete();
        $this->grant($relationship, PermissionGroup::HealthDataView->value);
        $this->assertTrue($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::HealthDataView->value));
        $this->assertFalse($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::HealthDataRecord->value));
        $this->assertFalse($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::MedicationsManage->value));

        CareRelationshipPermission::query()->where('care_relationship_id', $relationship->id)->delete();
        $this->grant($relationship, PermissionGroup::HealthDataRecord->value);
        $this->assertFalse($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::HealthDataView->value));
        $this->assertTrue($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::HealthDataRecord->value));
        $this->assertFalse($access->allows($caregiver, (int) $patientProfile->id, 'health_data.*'));
        $this->assertFalse($access->allows($caregiver, (int) $patientProfile->id, 'client.selected.permission'));
    }

    public function test_medication_permissions_are_exact_and_do_not_imply_each_other(): void
    {
        [, $patientProfile] = $this->patient();
        $caregiver = $this->caregiver();
        $relationship = $this->relationship($patientProfile, $caregiver, [PermissionGroup::MedicationsManage->value]);
        $access = app(PatientDataAccessContract::class);
        $this->actingAs($caregiver);

        $this->assertTrue($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::MedicationsManage->value));
        $this->assertFalse($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::MedicationAdherenceManage->value));
        $this->assertFalse($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::HealthDataView->value));

        CareRelationshipPermission::query()->where('care_relationship_id', $relationship->id)->delete();
        $this->grant($relationship, PermissionGroup::MedicationAdherenceManage->value);
        $this->assertFalse($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::MedicationsManage->value));
        $this->assertTrue($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::MedicationAdherenceManage->value));
        $this->assertFalse($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::HealthDataRecord->value));
    }

    public function test_caregiver_and_patient_accounts_must_both_be_active(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $caregiver = $this->caregiver();
        $this->relationship($patientProfile, $caregiver, [PermissionGroup::HealthDataView->value]);
        $access = app(PatientDataAccessContract::class);

        $this->actingAs($caregiver);
        $this->assertTrue($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::HealthDataView->value));
        $patient->forceFill(['status' => 'inactive'])->save();
        $this->assertFalse($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::HealthDataView->value));

        $patient->forceFill(['status' => 'active'])->save();
        $caregiver->forceFill(['status' => 'inactive'])->save();
        $this->actingAs($caregiver);
        $this->assertFalse($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::HealthDataView->value));
    }

    public function test_caregiver_profile_and_exact_patient_relationship_are_required(): void
    {
        [, $patientProfile] = $this->patient();
        [, $otherPatientProfile] = $this->patient();
        $caregiver = $this->caregiver();
        $nonCaregiver = User::factory()->create();
        $this->completeProfile($nonCaregiver, ['patient']);
        $this->relationship($patientProfile, $nonCaregiver, [PermissionGroup::HealthDataView->value]);
        $this->relationship($patientProfile, $caregiver, [PermissionGroup::HealthDataView->value]);
        $otherCaregiver = $this->caregiver();
        $this->relationship($patientProfile, $otherCaregiver, [PermissionGroup::HealthDataView->value]);
        $access = app(PatientDataAccessContract::class);
        $this->actingAs($caregiver);

        $this->assertFalse($access->allows($caregiver, (int) $otherPatientProfile->id, PermissionGroup::HealthDataView->value));
        $this->assertFalse($access->allows($otherCaregiver, (int) $patientProfile->id, PermissionGroup::HealthDataView->value));

        $this->actingAs($nonCaregiver);
        $this->assertFalse($access->allows($nonCaregiver, (int) $patientProfile->id, PermissionGroup::HealthDataView->value));
    }

    public function test_terminated_relationship_and_its_historical_permissions_never_authorize(): void
    {
        [, $patientProfile] = $this->patient();
        $caregiver = $this->caregiver();
        $terminated = $this->relationship($patientProfile, $caregiver, [PermissionGroup::HealthDataView->value]);
        $terminated->forceFill(['status' => CareRelationshipStatus::Terminated->value])->save();
        $access = app(PatientDataAccessContract::class);
        $this->actingAs($caregiver);

        $this->assertFalse($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::HealthDataView->value));
        $this->assertSame(1, CareRelationshipPermission::query()->where('care_relationship_id', $terminated->id)->count());

        $active = $this->relationship($patientProfile, $caregiver, [PermissionGroup::HealthDataRecord->value]);
        $this->assertFalse($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::HealthDataView->value));
        $this->assertTrue($access->allows($caregiver, (int) $patientProfile->id, PermissionGroup::HealthDataRecord->value));
        $this->assertSame(CareRelationshipStatus::Terminated->value, $terminated->fresh()->status);
        $this->assertSame(CareRelationshipStatus::Active->value, $active->fresh()->status);
    }

    public function test_profile_creator_is_primary_caregiver_with_complete_patient_scoped_permissions(): void
    {
        $representative = $this->caregiver();
        $createdOnBehalf = app(PatientProfileManager::class)->createForAnotherPerson((int) $representative->id, [
            'full_name' => 'Representative-managed profile',
            'date_of_birth' => '1950-01-01',
            'gender' => 'female',
        ]);
        $access = app(PatientDataAccessContract::class);
        $this->actingAs($representative);

        $this->assertFalse($access->allowsPatientSelfAccess($representative, (int) $createdOnBehalf->id));
        $relationship = CareRelationship::query()->where('patient_profile_id', $createdOnBehalf->id)
            ->where('caregiver_user_id', $representative->id)->firstOrFail();
        $this->assertSame(CareRelationshipStatus::Active->value, $relationship->status);
        $this->assertEqualsCanonicalizing(
            PermissionGroup::primaryCaregiverSet(),
            $relationship->permissionGroups()->pluck('permission_group')->all(),
        );
        app(AssignPrimaryCaregiverRelationship::class)->handle(new PatientProfileCreatedOnBehalf(
            patientProfileId: (int) $createdOnBehalf->id,
            creatorUserId: (int) $representative->id,
        ));
        $this->assertSame(1, CareRelationship::query()->where('patient_profile_id', $createdOnBehalf->id)->count());
        $this->assertSame(count(PermissionGroup::primaryCaregiverSet()), CareRelationshipPermission::query()
            ->where('care_relationship_id', $relationship->id)->count());
        $this->assertTrue(app(PatientDataAccessContract::class)->hasActiveRelationship($representative, (int) $createdOnBehalf->id));
        foreach (PermissionGroup::cases() as $permission) {
            $this->assertTrue($access->allowsCaregiverPermission($representative, (int) $createdOnBehalf->id, $permission));
        }
        $otherCaregiver = $this->caregiver();
        $this->assertFalse(app(PatientDataAccessContract::class)->hasActiveRelationship($otherCaregiver, (int) $createdOnBehalf->id));
        foreach (PermissionGroup::cases() as $permission) {
            $this->assertFalse(app(PatientDataAccessContract::class)->allowsCaregiverPermission($otherCaregiver, (int) $createdOnBehalf->id, $permission));
        }

        $unrelatedPatient = $this->patientCreatedOnBehalf($this->caregiver());
        $this->assertFalse($access->hasActiveRelationship($representative, (int) $unrelatedPatient->id));
        foreach (PermissionGroup::cases() as $permission) {
            $this->assertFalse($access->allowsCaregiverPermission($representative, (int) $unrelatedPatient->id, $permission));
        }
        $this->assertSame(2, CareRelationship::query()->count());
    }

    public function test_profile_creator_can_open_workspace_and_healthcare_pages(): void
    {
        $creator = $this->caregiver();
        $patient = $this->patientCreatedOnBehalf($creator);
        $this->actingAs($creator);

        $this->get(route('patient-workspace.show', ['patientProfile' => $patient->id]))->assertOk();
        $this->get(route('health-data.index', ['patientProfile' => $patient->id]))->assertOk();
        $this->get(route('medication-management.index', ['patientProfile' => $patient->id]))->assertOk();
        $this->get(route('medication-adherence.doses.index', ['patientProfile' => $patient->id]))->assertOk();
    }

    public function test_authorization_fails_closed_when_identity_cannot_verify_account_status(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $access = new CareRelationshipAccessChecker(
            new class implements ActiveAccountContract
            {
                public function isActive(Authenticatable $account): bool
                {
                    throw new \RuntimeException('Identity status unavailable.');
                }
            },
            app(AccountDirectoryContract::class),
            app(PatientAuthorizationProfileContract::class),
        );
        $this->actingAs($patient);

        $this->assertFalse($access->allowsPatientSelfAccess($patient, (int) $patientProfile->id));
        $this->assertFalse($access->allows($patient, (int) $patientProfile->id, PermissionGroup::HealthDataView->value));
    }

    /** @return array{User, PatientProfile} */
    private function patient(): array
    {
        $user = User::factory()->create();
        $profile = $this->completeProfile($user, ['patient']);
        app(PatientProfileManager::class)->createForSelf((int) $user->id);

        return [$user->fresh(), PatientProfile::query()->where('personal_profile_id', $profile->id)->firstOrFail()];
    }

    private function caregiver(): User
    {
        $user = User::factory()->create();
        $this->completeProfile($user, ['caregiver']);
        app(CaregiverProfileManager::class)->createForOwner((int) $user->id);

        return $user->fresh();
    }

    private function patientCreatedOnBehalf(User $representative): PatientProfile
    {
        return app(PatientProfileManager::class)->createForAnotherPerson((int) $representative->id, [
            'full_name' => 'WP06 accountless patient',
            'date_of_birth' => '1950-01-01',
            'gender' => 'female',
        ]);
    }

    private function completeProfile(User $user, array $roles): PersonalProfile
    {
        $profile = PersonalProfile::query()->create([
            'user_id' => $user->id,
            'full_name' => 'WP06 '.implode('/', $roles),
            'date_of_birth' => '1990-01-01',
            'gender' => 'female',
            'profile_completion_status' => 'incomplete',
        ]);
        $rolesContract = app(InitialRoleSelectionContract::class);
        $rolesContract->replaceForProfile((int) $profile->id, $roles);
        DB::transaction(function () use ($profile, $rolesContract): void {
            $locked = PersonalProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $this->assertTrue($rolesContract->hasValidInitialSelectionForCompletion((int) $locked->id));
            $locked->profile_completion_status = 'complete';
            $locked->role_selection_locked_at = now();
            $locked->save();
        });

        return $profile->fresh();
    }

    /** @param list<string> $permissions */
    private function relationship(PatientProfile $patient, User $caregiver, array $permissions): CareRelationship
    {
        $invitation = CareInvitation::query()->create([
            'patient_profile_id' => $patient->id,
            'inviter_user_id' => $patient->created_by_user_id,
            'invitee_user_id' => $caregiver->id,
            'request_direction' => 'invitation',
            'status' => 'ACCEPTED',
            'expires_at' => now()->addDay(),
            'responded_at' => now(),
        ]);
        $relationship = CareRelationship::query()->create([
            'patient_profile_id' => $patient->id,
            'caregiver_user_id' => $caregiver->id,
            'source_invitation_id' => $invitation->id,
            'status' => CareRelationshipStatus::Active->value,
            'activated_at' => now(),
        ]);
        foreach ($permissions as $permission) {
            $this->grant($relationship, $permission);
        }

        return $relationship;
    }

    private function grant(CareRelationship $relationship, string $permission): void
    {
        CareRelationshipPermission::query()->create([
            'care_relationship_id' => $relationship->id,
            'permission_group' => $permission,
        ]);
    }
}
