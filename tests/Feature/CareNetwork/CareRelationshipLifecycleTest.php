<?php

namespace Tests\Feature\CareNetwork;

use App\Models\User;
use App\Modules\CareNetwork\Contracts\CareRelationshipAccessContract;
use App\Modules\CareNetwork\Domain\CareRelationshipStatus;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\CareNetwork\Models\CareInvitation;
use App\Modules\CareNetwork\Models\CareRelationship;
use App\Modules\CareNetwork\Models\CareRelationshipPermission;
use App\Modules\UserManagement\Application\CaregiverProfileManager;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\AuthorizedRepresentativeAssignment;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\MySqlIntegrationTestCase;

class CareRelationshipLifecycleTest extends MySqlIntegrationTestCase
{
    use RefreshDatabase;

    public function test_patient_owner_can_terminate_and_audit_their_active_relationship(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $caregiver = $this->caregiver();
        $relationship = $this->relationship($patientProfile, $caregiver);

        $this->actingAs($patient)->post($this->terminateUrl($relationship))->assertRedirect(route('care-network.relationships.index'))
            ->assertSessionHas('status', 'تم إنهاء علاقة الرعاية.');

        $terminated = $relationship->fresh();
        $this->assertSame(CareRelationshipStatus::Terminated->value, $terminated->status);
        $this->assertNotNull($terminated->terminated_at);
        $this->assertSame($patient->id, $terminated->terminated_by_user_id);
        $this->assertDatabaseHas('audit_logs', [
            'event_type' => 'carenetwork.relationship.terminated',
            'actor_id' => $patient->id,
            'subject_type' => 'care_relationship',
            'subject_id' => (string) $relationship->id,
        ]);
        $audit = DB::table('audit_logs')->where('event_type', 'carenetwork.relationship.terminated')->firstOrFail();
        $metadata = json_decode((string) $audit->metadata, true);
        $this->assertSame($patientProfile->id, (int) $metadata['profile_id']);
        $this->assertSame($caregiver->id, (int) $metadata['caregiver_id']);
        $this->assertSame(CareRelationshipStatus::Active->value, $metadata['status_from']);
        $this->assertSame(CareRelationshipStatus::Terminated->value, $metadata['status_to']);
        $this->assertNotNull($audit->occurred_at);
    }

    public function test_current_representative_can_terminate_but_profile_creator_without_authority_cannot(): void
    {
        $representative = $this->caregiver();
        $patientProfile = $this->patientCreatedBy($representative);
        $caregiver = $this->caregiver();
        $relationship = $this->relationship($patientProfile, $caregiver);

        $this->actingAs($representative)->post($this->terminateUrl($relationship))->assertRedirect();
        $this->assertSame(CareRelationshipStatus::Terminated->value, $relationship->fresh()->status);

        $secondPatient = $this->patientCreatedBy($representative);
        $secondCaregiver = $this->caregiver();
        $secondRelationship = $this->relationship($secondPatient, $secondCaregiver);
        AuthorizedRepresentativeAssignment::query()->where('patient_profile_id', $secondPatient->id)->delete();

        $this->actingAs($representative)->post($this->terminateUrl($secondRelationship))->assertForbidden();
        $this->assertSame(CareRelationshipStatus::Active->value, $secondRelationship->fresh()->status);
    }

    public function test_caregiver_can_terminate_only_their_own_relationship(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $caregiver = $this->caregiver();
        $otherCaregiver = $this->caregiver();
        $relationship = $this->relationship($patientProfile, $caregiver);
        $otherRelationship = $this->relationship($patientProfile, $otherCaregiver);

        $this->actingAs($caregiver)->post($this->terminateUrl($relationship))->assertRedirect();
        $this->actingAs($caregiver)->post($this->terminateUrl($otherRelationship))->assertForbidden();

        $this->assertSame(CareRelationshipStatus::Terminated->value, $relationship->fresh()->status);
        $this->assertSame(CareRelationshipStatus::Active->value, $otherRelationship->fresh()->status);
    }

    public function test_unrelated_and_unauthenticated_actors_cannot_terminate_a_relationship(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $caregiver = $this->caregiver();
        $unrelated = $this->caregiver();
        $relationship = $this->relationship($patientProfile, $caregiver);

        $this->actingAs($unrelated)->post($this->terminateUrl($relationship))->assertForbidden();
        auth()->logout();
        $this->post($this->terminateUrl($relationship))->assertRedirect(route('identity.login'));
        $this->assertSame(CareRelationshipStatus::Active->value, $relationship->fresh()->status);
    }

    public function test_second_termination_is_safe_and_relationship_history_and_permissions_remain(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $caregiver = $this->caregiver();
        $relationship = $this->relationship($patientProfile, $caregiver);

        $this->actingAs($patient)->post($this->terminateUrl($relationship))->assertRedirect();
        $terminatedAt = $relationship->fresh()->terminated_at;
        $this->actingAs($patient)->from(route('care-network.relationships.index'))
            ->post($this->terminateUrl($relationship))->assertRedirect(route('care-network.relationships.index'))
            ->assertSessionHasErrors('relationship');

        $this->assertSame(CareRelationshipStatus::Terminated->value, $relationship->fresh()->status);
        $this->assertTrue($terminatedAt->equalTo($relationship->fresh()->terminated_at));
        $this->assertSame(1, CareRelationship::query()->whereKey($relationship->id)->count());
        $this->assertSame(4, CareRelationshipPermission::query()->where('care_relationship_id', $relationship->id)->count());
        $this->assertDatabaseHas('care_invitations', ['id' => $relationship->source_invitation_id]);
    }

    public function test_terminated_relationship_revokes_every_permission_without_deleting_permission_history(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $caregiver = $this->caregiver();
        $otherCaregiver = $this->caregiver();
        $relationship = $this->relationship($patientProfile, $caregiver);
        $otherRelationship = $this->relationship($patientProfile, $otherCaregiver, ['health_data.view']);
        $checker = app(CareRelationshipAccessContract::class);

        $this->actingAs($caregiver);
        foreach (PermissionGroup::cases() as $permission) {
            $this->assertTrue($checker->allows($caregiver, $patientProfile->id, $permission->value));
        }

        $this->actingAs($patient)->post($this->terminateUrl($relationship))->assertRedirect();
        $this->actingAs($caregiver);
        foreach (PermissionGroup::cases() as $permission) {
            $this->assertFalse($checker->allows($caregiver, $patientProfile->id, $permission->value));
        }
        $this->assertFalse($checker->allows($caregiver, $patientProfile->id, 'unknown.permission'));
        $this->assertSame(4, CareRelationshipPermission::query()->where('care_relationship_id', $relationship->id)->count());

        $this->actingAs($otherCaregiver);
        $this->assertTrue($checker->allows($otherCaregiver, $patientProfile->id, 'health_data.view'));
        $this->assertSame(CareRelationshipStatus::Active->value, $otherRelationship->fresh()->status);
    }

    public function test_relationship_page_shows_status_confirmation_action_and_hides_termination_afterwards(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $caregiver = $this->caregiver();
        $relationship = $this->relationship($patientProfile, $caregiver);

        $this->actingAs($patient)->get(route('care-network.relationships.index'))->assertOk()
            ->assertSee('الحالة: نشطة')->assertSee('إنهاء العلاقة')->assertSee('confirm(');
        $this->actingAs($patient)->post($this->terminateUrl($relationship))->assertRedirect();
        $this->actingAs($patient)->get(route('care-network.relationships.index'))->assertOk()
            ->assertSee('الحالة: منتهية')
            ->assertDontSee(route('care-network.relationships.terminate', ['relationship' => $relationship->id]));
    }

    public function test_termination_rolls_back_if_relationship_persistence_fails(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $caregiver = $this->caregiver();
        $relationship = $this->relationship($patientProfile, $caregiver);
        $injected = false;
        DB::listen(function ($query) use (&$injected): void {
            if (preg_match('/^\s*update\s+[`"]?care_relationships[`"]?\s+/i', $query->sql) === 1) {
                $injected = true;
                throw new RuntimeException('simulated relationship termination persistence failure');
            }
        });

        try {
            $this->actingAs($patient)->post($this->terminateUrl($relationship));
        } catch (RuntimeException $exception) {
            $this->assertSame('simulated relationship termination persistence failure', $exception->getMessage());
        }

        $this->assertTrue($injected);
        $this->assertSame(CareRelationshipStatus::Active->value, $relationship->fresh()->status);
        $this->assertNull($relationship->fresh()->terminated_at);
        $this->assertNull($relationship->fresh()->terminated_by_user_id);
        $this->assertSame(4, CareRelationshipPermission::query()->where('care_relationship_id', $relationship->id)->count());
        $this->assertDatabaseMissing('audit_logs', ['event_type' => 'carenetwork.relationship.terminated']);
    }

    public function test_wp02_and_wp03_can_reconnect_after_termination_without_reactivating_history(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $caregiver = $this->caregiver();
        $oldRelationship = $this->relationship($patientProfile, $caregiver);
        $this->actingAs($patient)->post($this->terminateUrl($oldRelationship))->assertRedirect();

        $this->actingAs($patient)->post(route('care-network.invitations.preview', ['patientProfile' => $patientProfile->id]), [
            'invitee_email' => $caregiver->email,
            'permission_groups' => ['health_data.view'],
        ])->assertRedirect();
        $this->actingAs($patient)->post(route('care-network.invitations.store', ['patientProfile' => $patientProfile->id]))->assertRedirect();
        $invitation = CareInvitation::query()->where('patient_profile_id', $patientProfile->id)->latest('id')->firstOrFail();
        $this->actingAs($caregiver)->post(route('care-network.invitations.accept', ['invitation' => $invitation->id]))->assertRedirect();

        $relationships = CareRelationship::query()->where('patient_profile_id', $patientProfile->id)
            ->where('caregiver_user_id', $caregiver->id)->orderBy('id')->get();
        $this->assertCount(2, $relationships);
        $this->assertSame(CareRelationshipStatus::Terminated->value, $relationships[0]->status);
        $this->assertSame(CareRelationshipStatus::Active->value, $relationships[1]->status);
        $this->assertNotSame($relationships[0]->id, $relationships[1]->id);
        $this->assertSame(1, CareRelationship::query()->where('patient_profile_id', $patientProfile->id)
            ->where('caregiver_user_id', $caregiver->id)->where('status', CareRelationshipStatus::Active->value)->count());
    }

    public function test_wp03_caregiver_request_can_reconnect_after_termination_and_keeps_old_history(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $caregiver = $this->caregiver();
        $oldRelationship = $this->relationship($patientProfile, $caregiver);
        $this->actingAs($patient)->post($this->terminateUrl($oldRelationship))->assertRedirect();

        $this->actingAs($caregiver)->post(route('care-network.requests.store'), ['patient_email' => $patient->email])->assertRedirect();
        $request = CareInvitation::query()->where('request_direction', 'caregiver_request')->latest('id')->firstOrFail();
        $this->actingAs($patient)->post(route('care-network.requests.accept', ['connectionRequest' => $request->id]))->assertRedirect();

        $relationships = CareRelationship::query()->where('patient_profile_id', $patientProfile->id)
            ->where('caregiver_user_id', $caregiver->id)->orderBy('id')->get();
        $this->assertCount(2, $relationships);
        $this->assertSame(CareRelationshipStatus::Terminated->value, $relationships[0]->status);
        $this->assertSame(CareRelationshipStatus::Active->value, $relationships[1]->status);
        $this->assertSame(2, CareRelationshipPermission::query()
            ->where('care_relationship_id', $relationships[1]->id)->count());
    }

    public function test_migration_refuses_to_remove_termination_history_or_metadata(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $caregiver = $this->caregiver();
        $relationship = $this->relationship($patientProfile, $caregiver);
        $this->actingAs($patient)->post($this->terminateUrl($relationship))->assertRedirect();

        $migration = require base_path('database/migrations/2026_11_18_000004_add_care_relationship_termination.php');
        try {
            $migration->down();
            $this->fail('Rollback must refuse while termination history exists.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Cannot roll back relationship termination metadata while terminated relationship history exists.', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasColumn('care_relationships', 'terminated_at'));
        $this->assertTrue(Schema::hasColumn('care_relationships', 'terminated_by_user_id'));
        $this->assertSame(CareRelationshipStatus::Terminated->value, $relationship->fresh()->status);
        $this->assertSame($patient->id, $relationship->fresh()->terminated_by_user_id);
    }

    /** @return array{User, PatientProfile} */
    private function patient(): array
    {
        $user = User::factory()->create();
        $profile = $this->completeProfile($user, ['patient']);
        $this->actingAs($user)->post(route('usermanagement.patients.store-self'))->assertRedirect();

        return [$user, PatientProfile::query()->where('personal_profile_id', $profile->id)->firstOrFail()];
    }

    private function patientCreatedBy(User $creator): PatientProfile
    {
        $this->actingAs($creator)->post(route('usermanagement.patients.store-other'), [
            'full_name' => 'WP04 represented patient',
            'date_of_birth' => '1950-01-02',
            'gender' => 'female',
        ])->assertRedirect();

        return PatientProfile::query()->where('created_by_user_id', $creator->id)->latest('id')->firstOrFail();
    }

    private function caregiver(): User
    {
        $user = User::factory()->create();
        $profile = $this->completeProfile($user, ['caregiver']);
        app(CaregiverProfileManager::class)->createForOwner((int) $user->id);

        return $user->fresh();
    }

    private function completeProfile(User $user, array $roles): PersonalProfile
    {
        $profile = PersonalProfile::query()->create([
            'user_id' => $user->id,
            'full_name' => 'WP04 '.implode('/', $roles),
            'date_of_birth' => '1990-01-01',
            'gender' => 'female',
            'profile_completion_status' => 'incomplete',
        ]);
        $contract = app(InitialRoleSelectionContract::class);
        $contract->replaceForProfile((int) $profile->id, $roles);
        DB::transaction(function () use ($profile, $contract): void {
            $locked = PersonalProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $this->assertTrue($contract->hasValidInitialSelectionForCompletion((int) $locked->id));
            $locked->profile_completion_status = 'complete';
            $locked->role_selection_locked_at = Carbon::now('UTC');
            $locked->save();
        });

        return $profile->fresh();
    }

    private function relationship(PatientProfile $patient, User $caregiver, ?array $permissions = null): CareRelationship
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
        foreach ($permissions ?? PermissionGroup::values() as $permission) {
            CareRelationshipPermission::query()->create([
                'care_relationship_id' => $relationship->id,
                'permission_group' => $permission,
            ]);
        }

        return $relationship;
    }

    private function terminateUrl(CareRelationship $relationship): string
    {
        return route('care-network.relationships.terminate', ['relationship' => $relationship->id]);
    }
}
