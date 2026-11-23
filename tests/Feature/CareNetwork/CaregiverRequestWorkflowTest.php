<?php

namespace Tests\Feature\CareNetwork;

use App\Models\User;
use App\Modules\CareNetwork\Domain\InvitationStatus;
use App\Modules\CareNetwork\Domain\CareRelationshipStatus;
use App\Modules\CareNetwork\Domain\RequestDirection;
use App\Modules\CareNetwork\Models\CareConnectionPair;
use App\Modules\CareNetwork\Models\CareInvitation;
use App\Modules\CareNetwork\Models\CareRelationship;
use App\Modules\CareNetwork\Models\CareRelationshipPermission;
use App\Modules\UserManagement\Application\CaregiverProfileManager;
use App\Modules\UserManagement\Application\PatientProfileManager;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\AuthorizedRepresentativeAssignment;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use App\Modules\Notifications\Domain\InAppNotificationType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\MySqlIntegrationTestCase;

class CaregiverRequestWorkflowTest extends MySqlIntegrationTestCase
{
    use RefreshDatabase;

    public function test_valid_submission_does_not_expose_patient_identity_or_request_status_to_caregiver(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $caregiver = $this->caregiver();

        $this->actingAs($caregiver)->post(route('care-network.requests.store'), ['patient_email' => $patient->email])
            ->assertRedirect(route('care-network.requests.create'))
            ->assertSessionHas('status', 'تم استلام الطلب. إذا كان الحساب مؤهلًا فسيصل الطلب للمراجعة.');

        $request = CareInvitation::query()->firstOrFail();
        $this->assertSame(RequestDirection::CaregiverRequest->value, $request->request_direction);
        $this->assertSame(InvitationStatus::Pending->value, $request->status);
        $this->assertSame($caregiver->id, $request->inviter_user_id);
        $this->assertSame($patient->id, $request->invitee_user_id);
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $request->expires_at->timestamp, 60);
        $pair = CareConnectionPair::query()->firstOrFail();
        $this->assertSame(RequestDirection::CaregiverRequest->value, $pair->pending_request_direction);
        $this->assertSame($request->id, $pair->pending_request_id);
        $this->assertDatabaseCount('care_relationships', 0);
        $this->actingAs($caregiver)->get(route('care-network.requests.create'))->assertOk()
            ->assertDontSee($patient->email)->assertDontSee('WP03 patient')
            ->assertDontSee('بانتظار المراجعة')->assertDontSee('PENDING')->assertDontSee('health_data');
    }

    public function test_request_for_a_dependent_profile_is_routed_to_its_responsible_account(): void
    {
        $responsible = $this->caregiver();
        $patientProfile = app(PatientProfileManager::class)->createForAnotherPerson($responsible->id, [
            'full_name' => 'WP03 dependent patient',
            'date_of_birth' => '2015-05-05',
            'gender' => 'female',
        ]);
        $caregiver = $this->caregiver();

        $this->actingAs($caregiver)->post(route('care-network.requests.store'), [
            'patient_email' => $responsible->email,
        ])->assertRedirect();

        $request = CareInvitation::query()->firstOrFail();
        $this->assertSame($patientProfile->id, $request->patient_profile_id);
        $this->assertSame($responsible->id, $request->invitee_user_id);
        $this->assertDatabaseHas('in_app_notifications', [
            'recipient_account_id' => $responsible->id,
            'type' => InAppNotificationType::CaregiverRequestCreated->value,
            'event_key' => InAppNotificationType::CaregiverRequestCreated->value.':'.$request->id.':created',
        ]);

        $unrelated = $this->caregiver();
        $this->actingAs($unrelated)->get(route('care-network.requests.incoming'))
            ->assertOk()->assertDontSee($caregiver->email);
        $this->actingAs($unrelated)->post(route('care-network.requests.accept', [
            'connectionRequest' => $request->id,
        ]))->assertNotFound();

        $this->actingAs($responsible)->get(route('care-network.requests.incoming'))
            ->assertOk()->assertSee($caregiver->email);
        $this->actingAs($responsible)->post(route('care-network.requests.accept', [
            'connectionRequest' => $request->id,
        ]))->assertRedirect();

        $this->assertSame(InvitationStatus::Accepted->value, $request->fresh()->status);
        $this->assertDatabaseHas('care_relationships', [
            'patient_profile_id' => $patientProfile->id,
            'caregiver_user_id' => $caregiver->id,
            'status' => CareRelationshipStatus::Active->value,
        ]);
    }

    public function test_responsible_account_can_reject_a_request_for_a_dependent_profile(): void
    {
        $responsible = $this->caregiver();
        $patientProfile = app(PatientProfileManager::class)->createForAnotherPerson($responsible->id, [
            'full_name' => 'WP03 dependent patient',
            'date_of_birth' => '2015-05-05',
            'gender' => 'female',
        ]);
        $caregiver = $this->caregiver();

        $this->actingAs($caregiver)->post(route('care-network.requests.store'), [
            'patient_email' => $responsible->email,
        ])->assertRedirect();

        $request = CareInvitation::query()->firstOrFail();
        $this->actingAs($responsible)->post(route('care-network.requests.reject', [
            'connectionRequest' => $request->id,
        ]))->assertRedirect();

        $this->assertSame(InvitationStatus::Rejected->value, $request->fresh()->status);
        $this->assertSame($responsible->id, $request->fresh()->responded_by_user_id);
        $this->assertDatabaseMissing('care_relationships', [
            'patient_profile_id' => $patientProfile->id,
            'caregiver_user_id' => $caregiver->id,
        ]);
    }

    public function test_unknown_and_ineligible_email_submissions_have_indistinguishable_caregiver_pages(): void
    {
        $caregiver = $this->caregiver();
        $ineligible = User::factory()->create();
        $inactive = User::factory()->create(['status' => 'suspended']);
        $responses = [];
        foreach (['missing@example.test', $ineligible->email, $inactive->email] as $email) {
            $this->actingAs($caregiver)->from(route('care-network.requests.create'))
                ->post(route('care-network.requests.store'), ['patient_email' => $email])
                ->assertRedirect(route('care-network.requests.create'))
                ->assertSessionHas('status', 'تم استلام الطلب. إذا كان الحساب مؤهلًا فسيصل الطلب للمراجعة.');
            $responses[] = $this->actingAs($caregiver)->get(route('care-network.requests.create'))->assertOk()->getContent();
        }
        $selfRequestUser = $this->dualRoleCaregiverPatient();
        $this->actingAs($selfRequestUser)->from(route('care-network.requests.create'))
            ->post(route('care-network.requests.store'), ['patient_email' => $selfRequestUser->email])
            ->assertRedirect(route('care-network.requests.create'))
            ->assertSessionHas('status', 'تم استلام الطلب. إذا كان الحساب مؤهلًا فسيصل الطلب للمراجعة.');

        foreach (array_slice($responses, 1) as $body) {
            $this->assertSame($responses[0], $body);
        }
        $this->assertDatabaseCount('care_invitations', 0);
        $this->assertDatabaseCount('care_connection_pairs', 0);
        $this->assertFalse(Route::has('care-network.requests.outgoing'));
    }

    public function test_patient_without_an_eligible_caregiver_profile_cannot_open_request_form(): void
    {
        [$patient] = $this->patient();
        $this->actingAs($patient)->get(route('care-network.requests.create'))->assertForbidden();
    }

    public function test_patient_acceptance_assigns_only_the_canonical_basic_permission_set(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $caregiver = $this->caregiver();
        $this->actingAs($caregiver)->post(route('care-network.requests.store'), ['patient_email' => $patient->email])->assertRedirect();
        $request = CareInvitation::query()->firstOrFail();

        $this->actingAs($patient)->get(route('care-network.requests.incoming'))->assertOk()
            ->assertSee('WP03 caregiver')->assertSee($caregiver->email)
            ->assertDontSee('health_data.view')->assertDontSee('health_data.record')
            ->assertDontSee('medications.manage')->assertDontSee('medication_adherence.manage');
        $this->actingAs($patient)->post(route('care-network.requests.accept', ['connectionRequest' => $request->id]))->assertRedirect();

        $relationship = CareRelationship::query()->firstOrFail();
        $this->assertSame(InvitationStatus::Accepted->value, $request->fresh()->status);
        $this->assertSame($patient->id, $request->fresh()->responded_by_user_id);
        $groups = CareRelationshipPermission::query()->where('care_relationship_id', $relationship->id)->pluck('permission_group')->all();
        $this->assertEqualsCanonicalizing(['health_data.view', 'health_data.record'], $groups);
        $this->assertNotContains('medications.manage', $groups);
        $this->assertNotContains('medication_adherence.manage', $groups);
    }

    public function test_authorized_representative_can_approve_but_unrelated_actor_cannot(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $caregiver = $this->caregiver();
        $representative = $this->caregiver();
        AuthorizedRepresentativeAssignment::query()->create([
            'patient_profile_id' => $patientProfile->id,
            'representative_user_id' => $representative->id,
            'assigned_by_user_id' => $patient->id,
            'assigned_at' => now(),
        ]);
        $this->actingAs($caregiver)->post(route('care-network.requests.store'), ['patient_email' => $patient->email])->assertRedirect();
        $request = CareInvitation::query()->firstOrFail();
        $this->actingAs($representative)->get(route('care-network.requests.incoming'))->assertOk()->assertSee($caregiver->email);
        $this->actingAs($representative)->post(route('care-network.requests.accept', ['connectionRequest' => $request->id]))->assertRedirect();
        $this->assertSame($representative->id, $request->fresh()->responded_by_user_id);
        $this->assertDatabaseCount('care_relationships', 1);
    }

    public function test_representative_authority_is_rechecked_inside_acceptance_transaction(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $representative = $this->caregiver();
        $caregiver = $this->caregiver();
        $assignment = AuthorizedRepresentativeAssignment::query()->create([
            'patient_profile_id' => $patientProfile->id,
            'representative_user_id' => $representative->id,
            'assigned_by_user_id' => $patient->id,
            'assigned_at' => now(),
        ]);
        $this->actingAs($caregiver)->post(route('care-network.requests.store'), ['patient_email' => $patient->email])->assertRedirect();
        $request = CareInvitation::query()->firstOrFail();
        $authorityCheckCount = 0;
        $authorityRevokedBeforeTransactionalCheck = false;

        DB::connection()->beforeExecuting(function (string $sql) use (&$authorityCheckCount, &$authorityRevokedBeforeTransactionalCheck, $assignment): void {
            $normalized = strtolower(str_replace(['`', '"'], '', $sql));
            if (str_contains($normalized, 'authorized_representative_assignments')
                && str_starts_with(ltrim($normalized), 'select')) {
                $authorityCheckCount++;
                if ($authorityCheckCount === 2) {
                    $authorityRevokedBeforeTransactionalCheck = true;
                    DB::table('authorized_representative_assignments')->where('id', $assignment->id)->delete();
                }
            }
        });

        $this->actingAs($representative)->post(route('care-network.requests.accept', ['connectionRequest' => $request->id]))->assertNotFound();

        $this->assertTrue($authorityRevokedBeforeTransactionalCheck, 'The authorization change must occur immediately before the transactional authority query.');
        $this->assertSame(InvitationStatus::Pending->value, $request->fresh()->status);
        $this->assertDatabaseCount('care_relationships', 0);
        $this->assertDatabaseCount('care_relationship_permissions', 0);
        $this->assertDatabaseHas('authorized_representative_assignments', ['id' => $assignment->id]);
        $this->assertSame($request->id, (int) CareConnectionPair::query()->firstOrFail()->pending_request_id);
    }

    public function test_unrelated_patient_cannot_review_or_process_another_patients_request(): void
    {
        [$patient] = $this->patient();
        $caregiver = $this->caregiver();
        $this->actingAs($caregiver)->post(route('care-network.requests.store'), ['patient_email' => $patient->email])->assertRedirect();
        $request = CareInvitation::query()->firstOrFail();
        [$unrelated] = $this->patient();

        $this->actingAs($unrelated)->get(route('care-network.requests.incoming'))->assertOk()->assertDontSee($caregiver->email);
        $this->actingAs($unrelated)->post(route('care-network.requests.accept', ['connectionRequest' => $request->id]))->assertNotFound();
        $this->assertSame(InvitationStatus::Pending->value, $request->fresh()->status);
        $this->assertDatabaseCount('care_relationships', 0);
    }

    public function test_acceptance_rolls_back_relationship_and_permissions_if_assignment_fails(): void
    {
        [$patient] = $this->patient();
        $caregiver = $this->caregiver();
        $this->actingAs($caregiver)->post(route('care-network.requests.store'), ['patient_email' => $patient->email])->assertRedirect();
        $request = CareInvitation::query()->firstOrFail();
        $injected = false;
        DB::listen(function ($query) use (&$injected): void {
            $sql = strtolower(str_replace(['`', '"'], '', $query->sql));
            if (preg_match('/^\s*insert\s+into\s+care_relationship_permissions\s*(?:\(|\s|$)/', $sql) === 1) {
                $injected = true;
                throw new RuntimeException('simulated WP03 permission persistence failure');
            }
        });

        try {
            $this->actingAs($patient)->post(route('care-network.requests.accept', ['connectionRequest' => $request->id]));
        } catch (RuntimeException $exception) {
            $this->assertSame('simulated WP03 permission persistence failure', $exception->getMessage());
        }

        $this->assertTrue($injected, 'Permission assignment failure injection must fire.');
        $this->assertSame(InvitationStatus::Pending->value, $request->fresh()->status);
        $this->assertDatabaseCount('care_relationships', 0);
        $this->assertDatabaseCount('care_relationship_permissions', 0);
        $this->assertSame($request->id, CareConnectionPair::query()->firstOrFail()->pending_request_id);
    }

    public function test_rejection_cancellation_and_expiration_preserve_history_and_release_pair(): void
    {
        [$patient] = $this->patient();
        $caregiver = $this->caregiver();
        $this->actingAs($caregiver)->post(route('care-network.requests.store'), ['patient_email' => $patient->email])->assertRedirect();
        $rejected = CareInvitation::query()->firstOrFail();
        $this->actingAs($patient)->post(route('care-network.requests.reject', ['connectionRequest' => $rejected->id]))->assertRedirect();
        $this->assertSame(InvitationStatus::Rejected->value, $rejected->fresh()->status);
        $this->assertDatabaseCount('care_relationship_permissions', 0);

        $this->actingAs($caregiver)->post(route('care-network.requests.store'), ['patient_email' => $patient->email])->assertRedirect();
        $cancelled = CareInvitation::query()->where('request_direction', RequestDirection::CaregiverRequest->value)->latest('id')->firstOrFail();
        $this->actingAs($caregiver)->post(route('care-network.requests.cancel'), ['patient_email' => $patient->email])
            ->assertRedirect(route('care-network.requests.create'))
            ->assertSessionHas('status', 'تم استلام طلب الإلغاء. إذا وُجد طلب معلّق مطابق فسيُلغى.');
        $this->assertSame(InvitationStatus::Cancelled->value, $cancelled->fresh()->status);

        $this->actingAs($caregiver)->post(route('care-network.requests.store'), ['patient_email' => $patient->email])->assertRedirect();
        $expired = CareInvitation::query()->where('request_direction', RequestDirection::CaregiverRequest->value)->latest('id')->firstOrFail();
        $expired->forceFill(['expires_at' => now()->subSecond()])->save();
        $this->actingAs($patient)->post(route('care-network.requests.reject', ['connectionRequest' => $expired->id]))
            ->assertRedirect()->assertSessionHas('status', 'انتهت صلاحية الطلب.');
        $this->assertSame(InvitationStatus::Expired->value, $expired->fresh()->status);
        $this->assertDatabaseCount('care_invitations', 3);
        $this->assertDatabaseCount('care_relationships', 0);
        $this->assertNull(CareConnectionPair::query()->firstOrFail()->pending_request_id);
    }

    public function test_matching_and_non_matching_cancellation_feedback_is_identical_and_history_is_preserved(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $caregiver = $this->caregiver();
        $this->actingAs($caregiver)->post(route('care-network.requests.store'), ['patient_email' => $patient->email])->assertRedirect();
        $request = CareInvitation::query()->firstOrFail();

        $matching = $this->actingAs($caregiver)->post(route('care-network.requests.cancel'), ['patient_email' => $patient->email])
            ->assertRedirect(route('care-network.requests.create'))->assertSessionHas('status');
        $nonMatching = $this->actingAs($caregiver)->post(route('care-network.requests.cancel'), ['patient_email' => 'missing@example.test'])
            ->assertRedirect(route('care-network.requests.create'))->assertSessionHas('status');

        $this->assertSame($matching->getSession()->get('status'), $nonMatching->getSession()->get('status'));
        $this->assertSame('تم استلام طلب الإلغاء. إذا وُجد طلب معلّق مطابق فسيُلغى.', $matching->getSession()->get('status'));
        $this->assertSame(InvitationStatus::Cancelled->value, $request->fresh()->status);
        $this->assertDatabaseHas('care_invitations', ['id' => $request->id, 'patient_profile_id' => $patientProfile->id]);
        $pair = CareConnectionPair::query()->where('patient_profile_id', $patientProfile->id)->where('caregiver_user_id', $caregiver->id)->firstOrFail();
        $this->assertNull($pair->pending_request_id);
        $this->assertSame(1, CareInvitation::query()->whereKey($request->id)->count());
    }

    public function test_caregiver_cannot_cancel_another_caregivers_request(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $requestingCaregiver = $this->caregiver();
        $otherCaregiver = $this->caregiver();
        $this->actingAs($requestingCaregiver)->post(route('care-network.requests.store'), ['patient_email' => $patient->email])->assertRedirect();
        $request = CareInvitation::query()->firstOrFail();

        $this->actingAs($otherCaregiver)->post(route('care-network.requests.cancel'), ['patient_email' => $patient->email])
            ->assertRedirect(route('care-network.requests.create'))
            ->assertSessionHas('status', 'تم استلام طلب الإلغاء. إذا وُجد طلب معلّق مطابق فسيُلغى.');

        $this->assertSame(InvitationStatus::Pending->value, $request->fresh()->status);
        $pair = CareConnectionPair::query()->where('patient_profile_id', $patientProfile->id)
            ->where('caregiver_user_id', $requestingCaregiver->id)->firstOrFail();
        $this->assertSame($request->id, (int) $pair->pending_request_id);
        $this->assertSame(1, CareInvitation::query()->count());
    }

    public function test_processed_request_cannot_be_cancelled_and_response_contains_no_patient_data(): void
    {
        [$patient] = $this->patient();
        $caregiver = $this->caregiver();
        $this->actingAs($caregiver)->post(route('care-network.requests.store'), ['patient_email' => $patient->email])->assertRedirect();
        $request = CareInvitation::query()->firstOrFail();
        $this->actingAs($patient)->post(route('care-network.requests.accept', ['connectionRequest' => $request->id]))->assertRedirect();

        $this->actingAs($caregiver)->post(route('care-network.requests.cancel'), ['patient_email' => $patient->email])
            ->assertRedirect(route('care-network.requests.create'))
            ->assertSessionHas('status', 'تم استلام طلب الإلغاء. إذا وُجد طلب معلّق مطابق فسيُلغى.');
        $this->assertSame(InvitationStatus::Accepted->value, $request->fresh()->status);
        $this->actingAs($caregiver)->get(route('care-network.requests.create'))->assertOk()
            ->assertDontSee($patient->email)->assertDontSee('WP03 patient')
            ->assertDontSee('ACCEPTED')->assertDontSee('health_data');
    }

    public function test_wp03_migration_rollback_refuses_to_discard_request_history_or_attribution(): void
    {
        [$patient] = $this->patient();
        $caregiver = $this->caregiver();
        $this->actingAs($caregiver)->post(route('care-network.requests.store'), ['patient_email' => $patient->email])->assertRedirect();

        $migration = require base_path('database/migrations/2026_11_18_000003_extend_care_invitations_for_caregiver_requests.php');
        try {
            $migration->down();
            $this->fail('WP-03 migration rollback must refuse while caregiver-request history exists.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Cannot roll back caregiver-request metadata while caregiver-request history exists.', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasColumn('care_invitations', 'request_direction'));
        $this->assertTrue(Schema::hasColumn('care_invitations', 'responded_by_user_id'));
        $this->assertDatabaseHas('care_invitations', ['request_direction' => RequestDirection::CaregiverRequest->value]);
    }

    public function test_duplicate_pending_and_wp02_cross_direction_conflict_share_reservation(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $caregiver = $this->caregiver();
        $this->actingAs($caregiver)->post(route('care-network.requests.store'), ['patient_email' => $patient->email])->assertRedirect();
        $this->actingAs($caregiver)->from(route('care-network.requests.create'))
            ->post(route('care-network.requests.store'), ['patient_email' => $patient->email])
            ->assertRedirect(route('care-network.requests.create'))
            ->assertSessionHas('status', 'تم استلام الطلب. إذا كان الحساب مؤهلًا فسيصل الطلب للمراجعة.');

        $this->actingAs($patient)->post(route('care-network.invitations.preview', ['patientProfile' => $patientProfile->id]), [
            'invitee_email' => $caregiver->email,
            'permission_groups' => ['health_data.view'],
        ])->assertRedirect();
        $this->actingAs($patient)->from(route('care-network.invitations.create', ['patientProfile' => $patientProfile->id]))
            ->post(route('care-network.invitations.store', ['patientProfile' => $patientProfile->id]))->assertSessionHasErrors('invitee_email');
        $this->assertDatabaseCount('care_invitations', 1);
        $this->assertDatabaseCount('care_relationships', 0);
    }

    public function test_acceptance_fails_when_either_account_becomes_inactive(): void
    {
        [$patient] = $this->patient();
        $caregiver = $this->caregiver();
        $this->actingAs($caregiver)->post(route('care-network.requests.store'), ['patient_email' => $patient->email])->assertRedirect();
        $request = CareInvitation::query()->firstOrFail();
        $caregiver->forceFill(['status' => 'suspended'])->save();
        $this->actingAs($patient)->post(route('care-network.requests.accept', ['connectionRequest' => $request->id]))
            ->assertForbidden();
        $this->assertSame(InvitationStatus::Pending->value, $request->fresh()->status);
        $this->assertDatabaseCount('care_relationships', 0);
        $this->assertDatabaseCount('care_relationship_permissions', 0);
    }

    public function test_patient_inactive_before_acceptance_cannot_be_overridden_by_representative(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $representative = $this->caregiver();
        $caregiver = $this->caregiver();
        AuthorizedRepresentativeAssignment::query()->create([
            'patient_profile_id' => $patientProfile->id,
            'representative_user_id' => $representative->id,
            'assigned_by_user_id' => $patient->id,
            'assigned_at' => now(),
        ]);
        $this->actingAs($caregiver)->post(route('care-network.requests.store'), ['patient_email' => $patient->email])->assertRedirect();
        $request = CareInvitation::query()->firstOrFail();
        $patient->forceFill(['status' => 'suspended'])->save();

        $this->actingAs($representative)->post(route('care-network.requests.accept', ['connectionRequest' => $request->id]))
            ->assertForbidden();
        $this->assertSame(InvitationStatus::Pending->value, $request->fresh()->status);
        $this->assertDatabaseCount('care_relationships', 0);
        $this->assertDatabaseCount('care_relationship_permissions', 0);
    }

    public function test_expiration_job_expires_caregiver_requests_too(): void
    {
        [$patient] = $this->patient();
        $caregiver = $this->caregiver();
        $this->actingAs($caregiver)->post(route('care-network.requests.store'), ['patient_email' => $patient->email])->assertRedirect();
        $request = CareInvitation::query()->firstOrFail();
        $request->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->artisan('care-network:expire-invitations')->assertSuccessful();
        $this->assertSame(InvitationStatus::Expired->value, $request->fresh()->status);
        $this->assertNull(CareConnectionPair::query()->firstOrFail()->pending_request_id);
    }

    /** @return array{User, PatientProfile} */
    private function patient(): array
    {
        $user = User::factory()->create();
        $profile = $this->completeProfile($user, ['patient']);
        $this->actingAs($user)->post(route('usermanagement.patients.store-self'))->assertRedirect();

        return [$user, PatientProfile::query()->where('personal_profile_id', $profile->id)->firstOrFail()];
    }

    private function caregiver(): User
    {
        $user = User::factory()->create();
        $profile = $this->completeProfile($user, ['caregiver']);
        app(CaregiverProfileManager::class)->createForOwner((int) $user->id);

        return $user->fresh();
    }

    private function dualRoleCaregiverPatient(): User
    {
        $user = User::factory()->create();
        $profile = $this->completeProfile($user, ['caregiver', 'patient']);
        app(CaregiverProfileManager::class)->createForOwner((int) $user->id);
        $this->actingAs($user)->post(route('usermanagement.patients.store-self'))->assertRedirect();

        return $user->fresh();
    }

    private function completeProfile(User $user, array $roles): PersonalProfile
    {
        $profile = PersonalProfile::query()->create([
            'user_id' => $user->id,
            'full_name' => 'WP03 '.implode('/', $roles),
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
            $locked->save();
        });

        return $profile->fresh();
    }
}
