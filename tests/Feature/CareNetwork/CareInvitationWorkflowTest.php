<?php

namespace Tests\Feature\CareNetwork;

use App\Models\User;
use App\Modules\CareNetwork\Application\CareInvitationManager;
use App\Modules\CareNetwork\Contracts\PendingPairRequestCoordinatorContract;
use App\Modules\CareNetwork\Domain\InvitationStatus;
use App\Modules\CareNetwork\Domain\PendingConnectionConflict;
use App\Modules\CareNetwork\Domain\PendingConnectionConflictReason;
use App\Modules\CareNetwork\Domain\RequestDirection;
use App\Modules\CareNetwork\Models\CareConnectionPair;
use App\Modules\CareNetwork\Models\CareInvitation;
use App\Modules\CareNetwork\Models\CareRelationship;
use App\Modules\CareNetwork\Models\CareRelationshipPermission;
use App\Modules\Identity\Contracts\AccountDirectoryContract;
use App\Modules\UserManagement\Application\CaregiverProfileManager;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Support\MySqlIntegrationTestCase;

class CareInvitationWorkflowTest extends MySqlIntegrationTestCase
{
    use RefreshDatabase;

    public function test_patient_can_invite_an_eligible_caregiver_with_selected_permissions(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        [$caregiver] = $this->eligibleCaregiver();

        $this->previewAndSend($patient, $patientProfile, $caregiver, ['health_data.view', 'medications.manage']);

        $invitation = CareInvitation::query()->with('permissionGroups')->firstOrFail();
        $this->assertSame(InvitationStatus::Pending->value, $invitation->status);
        $this->assertSame($patient->id, $invitation->inviter_user_id);
        $this->assertSame($caregiver->id, $invitation->invitee_user_id);
        $this->assertEqualsCanonicalizing(['health_data.view', 'medications.manage'], $invitation->permissionGroups->pluck('permission_group')->all());
        $this->assertTrue($invitation->expires_at->between(now()->addDays(6)->startOfMinute(), now()->addDays(7)->addMinute()));
        $this->assertDatabaseCount('care_relationships', 0);
    }

    public function test_confirmation_page_shows_invitee_and_permissions_without_creating_the_invitation(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        [$caregiver] = $this->eligibleCaregiver();

        $this->actingAs($patient)->post(route('care-network.invitations.preview', ['patientProfile' => $patientProfile->id]), [
            'invitee_email' => $caregiver->email,
            'permission_groups' => ['health_data.view'],
        ])->assertRedirect(route('care-network.invitations.confirm', ['patientProfile' => $patientProfile->id]));

        $this->actingAs($patient)->get(route('care-network.invitations.confirm', ['patientProfile' => $patientProfile->id]))
            ->assertOk()->assertSee($caregiver->email)->assertSee('عرض البيانات الصحية')->assertSee('بعد سبعة أيام من الإرسال');
        $this->assertDatabaseCount('care_invitations', 0);
    }

    public function test_authorized_representative_can_invite_but_unrelated_user_cannot(): void
    {
        [$representative, $patientProfile] = $this->proxyPatient();
        [$caregiver] = $this->eligibleCaregiver();
        $this->previewAndSend($representative, $patientProfile, $caregiver, ['health_data.view']);
        $this->assertDatabaseCount('care_invitations', 1);

        [$otherPatient] = $this->selfPatient();
        [$secondCaregiver] = $this->eligibleCaregiver();
        $this->actingAs($otherPatient)
            ->post(route('care-network.invitations.preview', ['patientProfile' => $patientProfile->id]), [
                'invitee_email' => $secondCaregiver->email,
                'permission_groups' => ['health_data.view'],
            ])->assertNotFound();
        $this->assertDatabaseCount('care_invitations', 1);
    }

    public function test_ineligible_and_unregistered_accounts_cannot_be_invited(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        $unregisteredEmail = 'missing-caregiver@example.test';

        $this->actingAs($patient)->post(route('care-network.invitations.preview', ['patientProfile' => $patientProfile->id]), [
            'invitee_email' => $unregisteredEmail,
            'permission_groups' => ['health_data.view'],
        ])->assertSessionHasErrors('invitee_email');

        $inactive = User::factory()->create();
        $this->completeProfile($inactive, 'caregiver');
        app(CaregiverProfileManager::class)->createForOwner((int) $inactive->id);
        $inactive->forceFill(['status' => 'suspended'])->save();

        $this->actingAs($patient)->post(route('care-network.invitations.preview', ['patientProfile' => $patientProfile->id]), [
            'invitee_email' => $inactive->email,
            'permission_groups' => ['health_data.view'],
        ])->assertSessionHasErrors('invitee_email');

        $incomplete = User::factory()->create();
        PersonalProfile::query()->create(['user_id' => $incomplete->id, 'profile_completion_status' => 'incomplete']);
        $this->actingAs($patient)->post(route('care-network.invitations.preview', ['patientProfile' => $patientProfile->id]), [
            'invitee_email' => $incomplete->email,
            'permission_groups' => ['health_data.view'],
        ])->assertSessionHasErrors('invitee_email');
        $this->assertDatabaseCount('care_invitations', 0);
    }

    public function test_empty_or_unapproved_permission_groups_are_rejected(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        [$caregiver] = $this->eligibleCaregiver();

        foreach ([[], ['admin.all'], ['health_data.view', 'health_data.view']] as $groups) {
            $this->actingAs($patient)->post(route('care-network.invitations.preview', ['patientProfile' => $patientProfile->id]), [
                'invitee_email' => $caregiver->email,
                'permission_groups' => $groups,
            ])->assertSessionHasErrors();
        }
        $this->assertDatabaseCount('care_invitations', 0);
    }

    public function test_invited_caregiver_alone_can_see_and_accept_invitation_and_client_cannot_change_permissions(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        [$caregiver] = $this->eligibleCaregiver();
        $this->previewAndSend($patient, $patientProfile, $caregiver, ['health_data.view', 'health_data.record']);
        $invitation = CareInvitation::query()->firstOrFail();

        [$unrelated] = $this->eligibleCaregiver();
        $this->actingAs($unrelated)->get(route('care-network.invitations.incoming'))->assertOk()->assertDontSee('Test patient');
        $this->actingAs($unrelated)->get(route('care-network.invitations.outgoing', ['patientProfile' => $patientProfile->id]))->assertNotFound();
        $this->actingAs($caregiver)->get(route('care-network.invitations.incoming'))
            ->assertOk()->assertSee('قبول الدعوة')->assertSee('عرض البيانات الصحية')->assertSee('تسجيل القياسات الصحية');

        $this->actingAs($caregiver)->post(route('care-network.invitations.accept', ['invitation' => $invitation->id]), [
            'permission_groups' => ['medications.manage'],
            'caregiver_user_id' => $unrelated->id,
        ])->assertRedirect(route('care-network.invitations.incoming'));

        $relationship = CareRelationship::query()->firstOrFail();
        $this->assertSame($patientProfile->id, $relationship->patient_profile_id);
        $this->assertSame($caregiver->id, $relationship->caregiver_user_id);
        $this->assertSame(InvitationStatus::Accepted->value, $invitation->fresh()->status);
        $this->assertEqualsCanonicalizing(
            ['health_data.view', 'health_data.record'],
            CareRelationshipPermission::query()->where('care_relationship_id', $relationship->id)->pluck('permission_group')->all(),
        );
        $this->assertDatabaseCount('care_relationships', 1);
        $this->actingAs($caregiver)->post(route('care-network.invitations.accept', ['invitation' => $invitation->id]))
            ->assertSessionHasErrors('invitation');
        $this->assertDatabaseCount('care_relationships', 1);
    }

    public function test_acceptance_is_atomic_when_permission_assignment_fails(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        [$caregiver] = $this->eligibleCaregiver();
        $this->previewAndSend($patient, $patientProfile, $caregiver, ['health_data.view']);
        $invitation = CareInvitation::query()->firstOrFail();

        $failureInjected = false;
        DB::listen(function ($query) use (&$failureInjected): void {
            $normalizedSql = strtolower(str_replace(['`', '"'], '', $query->sql));

            if (preg_match('/^\s*insert\s+into\s+care_relationship_permissions\s*(?:\(|\s|$)/', $normalizedSql) === 1) {
                $failureInjected = true;
                throw new RuntimeException('simulated permission persistence failure');
            }
        });

        try {
            $this->actingAs($caregiver)->post(route('care-network.invitations.accept', ['invitation' => $invitation->id]));
        } catch (RuntimeException $exception) {
            $this->assertSame('simulated permission persistence failure', $exception->getMessage());
        }

        $this->assertTrue($failureInjected, 'The permission persistence failure must be injected.');
        $this->assertSame(InvitationStatus::Pending->value, $invitation->fresh()->status);
        $this->assertDatabaseCount('care_relationships', 0);
        $this->assertDatabaseCount('care_relationship_permissions', 0);
    }

    public function test_wrong_caregiver_cannot_accept_and_disabled_caregiver_cannot_accept(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        [$caregiver] = $this->eligibleCaregiver();
        $this->previewAndSend($patient, $patientProfile, $caregiver, ['health_data.view']);
        $invitation = CareInvitation::query()->firstOrFail();
        [$other] = $this->eligibleCaregiver();
        $this->actingAs($other)->post(route('care-network.invitations.accept', ['invitation' => $invitation->id]))->assertNotFound();

        $caregiver->forceFill(['status' => 'suspended'])->save();
        $this->actingAs($caregiver)->post(route('care-network.invitations.accept', ['invitation' => $invitation->id]))
            ->assertRedirect(route('identity.login'));
        $this->assertSame(InvitationStatus::Pending->value, $invitation->fresh()->status);
        $this->assertDatabaseCount('care_relationships', 0);
    }

    public function test_expired_invitation_cannot_be_accepted_and_expiry_processing_is_idempotent(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        [$caregiver] = $this->eligibleCaregiver();
        $this->previewAndSend($patient, $patientProfile, $caregiver, ['health_data.view']);
        $invitation = CareInvitation::query()->firstOrFail();
        $invitation->forceFill(['expires_at' => now()->subSecond()])->save();

        $this->actingAs($caregiver)->post(route('care-network.invitations.accept', ['invitation' => $invitation->id]))
            ->assertRedirect()->assertSessionHas('status', 'انتهت صلاحية الدعوة.');
        $this->assertSame(InvitationStatus::Expired->value, $invitation->fresh()->status);
        $this->assertDatabaseCount('care_relationships', 0);
        $this->assertSame(0, app(CareInvitationManager::class)->expireDue());
    }

    public function test_reject_records_reason_without_relationship_and_renders_reason_escaped(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        [$caregiver] = $this->eligibleCaregiver();
        $this->previewAndSend($patient, $patientProfile, $caregiver, ['health_data.view']);
        $invitation = CareInvitation::query()->firstOrFail();
        $reason = '<script>alert(1)</script>';

        $this->actingAs($caregiver)->post(route('care-network.invitations.reject', ['invitation' => $invitation->id]), ['reason' => $reason])->assertRedirect();
        $this->assertSame(InvitationStatus::Rejected->value, $invitation->fresh()->status);
        $this->assertSame($reason, $invitation->fresh()->rejection_reason);
        $this->assertDatabaseCount('care_relationships', 0);

        $this->actingAs($patient)->get(route('care-network.invitations.outgoing', ['patientProfile' => $patientProfile->id]))
            ->assertOk()->assertSee(e($reason), false)->assertDontSee($reason, false);
    }

    public function test_creator_can_cancel_only_own_pending_invitation(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        [$caregiver] = $this->eligibleCaregiver();
        $this->previewAndSend($patient, $patientProfile, $caregiver, ['health_data.view']);
        $invitation = CareInvitation::query()->firstOrFail();
        [$otherPatient] = $this->selfPatient();

        $this->actingAs($otherPatient)->post(route('care-network.invitations.cancel', ['invitation' => $invitation->id]))->assertNotFound();
        $this->actingAs($patient)->post(route('care-network.invitations.cancel', ['invitation' => $invitation->id]))->assertRedirect();
        $this->assertSame(InvitationStatus::Cancelled->value, $invitation->fresh()->status);
        $this->assertDatabaseCount('care_relationships', 0);
    }

    public function test_second_pending_request_for_same_pair_is_blocked_through_shared_coordinator(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        [$caregiver] = $this->eligibleCaregiver();
        $pairs = app(PendingPairRequestCoordinatorContract::class);
        DB::transaction(function () use ($pairs, $patientProfile, $caregiver): void {
            $pair = $pairs->lockPair((int) $patientProfile->id, (int) $caregiver->id);
            $pairs->claim($pair, RequestDirection::CaregiverRequest->value, 777, now()->addDays(7));
        });

        $this->actingAs($patient)->post(route('care-network.invitations.preview', ['patientProfile' => $patientProfile->id]), [
            'invitee_email' => $caregiver->email,
            'permission_groups' => ['health_data.view'],
        ])->assertRedirect(route('care-network.invitations.confirm', ['patientProfile' => $patientProfile->id]));
        $this->actingAs($patient)->post(route('care-network.invitations.store', ['patientProfile' => $patientProfile->id]))
            ->assertSessionHasErrors('invitee_email');
        $this->assertDatabaseCount('care_invitations', 0);
    }

    public function test_expiry_command_releases_pair_reservation_for_a_new_request(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        [$caregiver] = $this->eligibleCaregiver();
        $this->previewAndSend($patient, $patientProfile, $caregiver, ['health_data.view']);
        $invitation = CareInvitation::query()->firstOrFail();
        $invitation->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->artisan('care-network:expire-invitations')->assertSuccessful();
        $this->assertSame(InvitationStatus::Expired->value, $invitation->fresh()->status);
        $pair = CareConnectionPair::query()->firstOrFail();
        $this->assertNull($pair->pending_request_id);
        $this->assertSame(0, app(CareInvitationManager::class)->expireDue());
    }

    public function test_duplicate_pending_invitation_is_not_created(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        [$caregiver] = $this->eligibleCaregiver();
        $this->previewAndSend($patient, $patientProfile, $caregiver, ['health_data.view']);

        $this->actingAs($patient)->post(route('care-network.invitations.preview', ['patientProfile' => $patientProfile->id]), [
            'invitee_email' => $caregiver->email,
            'permission_groups' => ['medications.manage'],
        ])->assertRedirect();
        $this->actingAs($patient)->post(route('care-network.invitations.store', ['patientProfile' => $patientProfile->id]))
            ->assertSessionHasErrors('invitee_email');
        $this->assertDatabaseCount('care_invitations', 1);
    }

    public function test_completed_caregiver_role_without_caregiver_profile_is_not_eligible(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        $caregiver = User::factory()->create();
        $this->completeProfile($caregiver, 'caregiver');

        $this->actingAs($patient)->post(route('care-network.invitations.preview', ['patientProfile' => $patientProfile->id]), [
            'invitee_email' => $caregiver->email,
            'permission_groups' => ['health_data.view'],
        ])->assertSessionHasErrors('invitee_email');
        $this->assertDatabaseCount('care_invitations', 0);
    }

    public function test_locked_account_statuses_recheck_inviter_and_invitee_inside_create_transaction(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        [$caregiver] = $this->eligibleCaregiver();
        $this->actingAs($patient);

        $directory = \Mockery::mock(AccountDirectoryContract::class);
        $directory->shouldReceive('findActiveAccountIdByEmail')->once()->with($caregiver->email)->andReturn((int) $caregiver->id);
        $directory->shouldReceive('isActiveAccountId')->once()->with((int) $patient->id)->andReturnTrue();
        $directory->shouldReceive('lockAccountStatuses')->once()->ordered()
            ->with([(int) $patient->id, (int) $caregiver->id])
            ->andReturn([(int) $patient->id => 'active', (int) $caregiver->id => 'suspended']);
        $this->app->instance(AccountDirectoryContract::class, $directory);

        try {
            app(CareInvitationManager::class)->create((int) $patient->id, (int) $patientProfile->id, $caregiver->email, ['health_data.view']);
            $this->fail('A caregiver suspended after initial preparation must not receive an invitation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invitee_email', $exception->errors());
        }

        $this->assertDatabaseCount('care_invitations', 0);
    }

    public function test_locked_account_status_recheck_blocks_suspended_inviter_inside_create_transaction(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        [$caregiver] = $this->eligibleCaregiver();
        $this->actingAs($patient);

        $directory = \Mockery::mock(AccountDirectoryContract::class);
        $directory->shouldReceive('findActiveAccountIdByEmail')->once()->with($caregiver->email)->andReturn((int) $caregiver->id);
        $directory->shouldReceive('isActiveAccountId')->once()->with((int) $patient->id)->andReturnTrue();
        $directory->shouldReceive('lockAccountStatuses')->once()
            ->with([(int) $patient->id, (int) $caregiver->id])
            ->andReturn([(int) $patient->id => 'suspended', (int) $caregiver->id => 'active']);
        $this->app->instance(AccountDirectoryContract::class, $directory);

        try {
            app(CareInvitationManager::class)->create((int) $patient->id, (int) $patientProfile->id, $caregiver->email, ['health_data.view']);
            $this->fail('A suspended inviter must not create an invitation.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('care_invitations', 0);
        }
    }

    public function test_locked_account_status_recheck_blocks_suspended_caregiver_during_acceptance(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        [$caregiver] = $this->eligibleCaregiver();
        $this->previewAndSend($patient, $patientProfile, $caregiver, ['health_data.view']);
        $invitation = CareInvitation::query()->firstOrFail();

        $directory = \Mockery::mock(AccountDirectoryContract::class);
        $directory->shouldReceive('lockAccountStatuses')->once()
            ->with([(int) $caregiver->id])
            ->andReturn([(int) $caregiver->id => 'suspended']);
        $this->app->instance(AccountDirectoryContract::class, $directory);

        try {
            app(CareInvitationManager::class)->respond((int) $caregiver->id, (int) $invitation->id, true);
            $this->fail('A caregiver found inactive under the transaction lock must not accept.');
        } catch (AuthorizationException) {
            $this->assertSame(InvitationStatus::Pending->value, $invitation->fresh()->status);
            $this->assertDatabaseCount('care_relationships', 0);
        }
    }

    public function test_existing_relationship_conflict_has_distinct_domain_reason_and_arabic_message(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        [$caregiver] = $this->eligibleCaregiver();
        $this->previewAndSend($patient, $patientProfile, $caregiver, ['health_data.view']);
        $invitation = CareInvitation::query()->firstOrFail();
        $this->actingAs($caregiver)->post(route('care-network.invitations.accept', ['invitation' => $invitation->id]))->assertRedirect();

        $this->actingAs($patient)->post(route('care-network.invitations.preview', ['patientProfile' => $patientProfile->id]), [
            'invitee_email' => $caregiver->email,
            'permission_groups' => ['health_data.view'],
        ])->assertRedirect(route('care-network.invitations.confirm', ['patientProfile' => $patientProfile->id]));

        $exception = null;
        try {
            app(CareInvitationManager::class)->create((int) $patient->id, (int) $patientProfile->id, $caregiver->email, ['health_data.view']);
        } catch (PendingConnectionConflict $conflict) {
            $exception = $conflict;
        }

        $this->assertNotNull($exception);
        $this->assertSame(PendingConnectionConflictReason::ExistingRelationship, $exception->reason);
        $this->assertDatabaseCount('care_invitations', 1);
        $this->assertDatabaseCount('care_relationships', 1);

        $response = $this->followingRedirects()
            ->from(route('care-network.invitations.create', ['patientProfile' => $patientProfile->id]))
            ->post(route('care-network.invitations.store', ['patientProfile' => $patientProfile->id]));
        $response->assertOk()->assertSee('توجد علاقة رعاية قائمة بالفعل بين الطرفين.');
    }

    public function test_pending_request_conflict_has_its_own_arabic_message_without_exposing_request_owner(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        [$caregiver] = $this->eligibleCaregiver();
        $pairs = app(PendingPairRequestCoordinatorContract::class);
        DB::transaction(function () use ($pairs, $patientProfile, $caregiver): void {
            $pair = $pairs->lockPair((int) $patientProfile->id, (int) $caregiver->id);
            $pairs->claim($pair, RequestDirection::CaregiverRequest->value, 987, now()->addDays(7));
        });

        $this->actingAs($patient)->post(route('care-network.invitations.preview', ['patientProfile' => $patientProfile->id]), [
            'invitee_email' => $caregiver->email,
            'permission_groups' => ['health_data.view'],
        ])->assertRedirect(route('care-network.invitations.confirm', ['patientProfile' => $patientProfile->id]));

        $this->followingRedirects()
            ->from(route('care-network.invitations.create', ['patientProfile' => $patientProfile->id]))
            ->post(route('care-network.invitations.store', ['patientProfile' => $patientProfile->id]))
            ->assertOk()
            ->assertSee('يوجد طلب ارتباط معلق بالفعل بين الطرفين.')
            ->assertDontSee('987');

        $this->assertDatabaseCount('care_invitations', 0);
        $this->assertDatabaseCount('care_relationships', 0);
    }

    public function test_rolled_back_pair_reservation_does_not_block_a_later_valid_invitation(): void
    {
        [$patient, $patientProfile] = $this->selfPatient();
        [$caregiver] = $this->eligibleCaregiver();
        $pairs = app(PendingPairRequestCoordinatorContract::class);

        try {
            DB::transaction(function () use ($pairs, $patientProfile, $caregiver): void {
                $pair = $pairs->lockPair((int) $patientProfile->id, (int) $caregiver->id);
                $pairs->claim($pair, RequestDirection::CaregiverRequest->value, 1234, now()->addDays(7));
                throw new RuntimeException('force reservation rollback');
            });
            $this->fail('The reservation transaction should roll back.');
        } catch (RuntimeException $exception) {
            $this->assertSame('force reservation rollback', $exception->getMessage());
        }

        $this->assertDatabaseCount('care_connection_pairs', 0);
        $this->previewAndSend($patient, $patientProfile, $caregiver, ['health_data.view']);
        $this->assertDatabaseCount('care_invitations', 1);
    }

    private function previewAndSend(User $actor, PatientProfile $patient, User $caregiver, array $groups): void
    {
        $routeId = $patient->id;
        $this->actingAs($actor)->post(route('care-network.invitations.preview', ['patientProfile' => $routeId]), [
            'invitee_email' => $caregiver->email,
            'permission_groups' => $groups,
        ])->assertRedirect(route('care-network.invitations.confirm', ['patientProfile' => $routeId]));

        $this->actingAs($actor)->post(route('care-network.invitations.store', ['patientProfile' => $routeId]), [
            'permission_groups' => ['medication_adherence.manage'],
            'invitee_user_id' => 999999,
        ])->assertRedirect(route('care-network.invitations.outgoing', ['patientProfile' => $routeId]));
    }

    /** @return array{User, PatientProfile} */
    private function selfPatient(): array
    {
        $patient = User::factory()->create();
        $this->completeProfile($patient, 'patient');
        $this->actingAs($patient)->post(route('usermanagement.patients.store-self'))->assertRedirect();

        return [$patient, PatientProfile::query()->where('created_by_user_id', $patient->id)->firstOrFail()];
    }

    /** @return array{User, PatientProfile} */
    private function proxyPatient(): array
    {
        [$representative] = $this->eligibleCaregiver();
        $this->actingAs($representative)->post(route('usermanagement.patients.store-other'), [
            'full_name' => 'Proxy Patient',
            'date_of_birth' => '1950-01-01',
            'gender' => 'female',
        ])->assertRedirect();

        return [$representative, PatientProfile::query()->where('created_by_user_id', $representative->id)->firstOrFail()];
    }

    /** @return array{User, PersonalProfile} */
    private function eligibleCaregiver(): array
    {
        $user = User::factory()->create();
        $profile = $this->completeProfile($user, 'caregiver');
        app(CaregiverProfileManager::class)->createForOwner((int) $user->id);

        return [$user, $profile];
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
