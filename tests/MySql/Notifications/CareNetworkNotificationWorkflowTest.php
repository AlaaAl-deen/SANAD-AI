<?php

namespace Tests\MySql\Notifications;

use App\Models\User;
use App\Modules\CareNetwork\Application\CaregiverRequestManager;
use App\Modules\CareNetwork\Application\CareInvitationManager;
use App\Modules\CareNetwork\Application\CareRelationshipManager;
use App\Modules\CareNetwork\Domain\CareRelationshipStatus;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\CareNetwork\Domain\RequestDirection;
use App\Modules\CareNetwork\Models\CareInvitation;
use App\Modules\CareNetwork\Models\CareRelationship;
use App\Modules\CareNetwork\Models\CareRelationshipPermission;
use App\Modules\Notifications\Domain\InAppNotificationType;
use App\Modules\Notifications\Models\InAppNotification;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\AuthorizedRepresentativeAssignment;
use App\Modules\UserManagement\Models\CaregiverProfile;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MySqlIntegrationTestCase;

class CareNetworkNotificationWorkflowTest extends MySqlIntegrationTestCase
{
    use DatabaseMigrations;

    protected function tearDown(): void
    {
        try {
            if (Schema::hasTable('care_relationships')) {
                $caregiverRequestIds = CareInvitation::query()
                    ->where('request_direction', RequestDirection::CaregiverRequest->value)->pluck('id');
                if ($caregiverRequestIds->isNotEmpty()) {
                    $requestRelationshipIds = CareRelationship::query()->whereIn('source_invitation_id', $caregiverRequestIds)->pluck('id');
                    DB::table('care_relationship_permissions')->whereIn('care_relationship_id', $requestRelationshipIds)->delete();
                    CareRelationship::query()->whereIn('source_invitation_id', $caregiverRequestIds)->delete();
                    CareInvitation::query()->whereIn('id', $caregiverRequestIds)->delete();
                }

                $terminatedIds = CareRelationship::query()->where('status', CareRelationshipStatus::Terminated->value)->pluck('id');
                if ($terminatedIds->isNotEmpty()) {
                    DB::table('care_relationship_permissions')->whereIn('care_relationship_id', $terminatedIds)->delete();
                    CareRelationship::query()->whereIn('id', $terminatedIds)->delete();
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_wp02_wp03_and_wp04_workflows_publish_private_safe_notifications_after_commit(): void
    {
        [$patient, $patientProfile] = $this->patient();
        $invitedCaregiver = $this->caregiver();
        Auth::login($patient);

        $invitation = app(CareInvitationManager::class)->create(
            (int) $patient->id,
            (int) $patientProfile->id,
            (string) $invitedCaregiver->email,
            ['health_data.view', 'medications.manage'],
        );
        $this->assertAudit('carenetwork.invitation.created', (int) $patient->id, 'care_invitation', (int) $invitation->id);
        $this->assertNotification($invitedCaregiver, InAppNotificationType::InvitationCreated, "care.invitation.created:{$invitation->id}:created");
        Auth::login($invitedCaregiver);
        app(CareInvitationManager::class)->respond((int) $invitedCaregiver->id, (int) $invitation->id, true);
        $activeInvitationRelationship = CareRelationship::query()->where('source_invitation_id', $invitation->id)->firstOrFail();
        $this->assertAudit('carenetwork.invitation.accepted', (int) $invitedCaregiver->id, 'care_invitation', (int) $invitation->id);
        $this->assertAudit('carenetwork.relationship.activated', (int) $invitedCaregiver->id, 'care_relationship', (int) $activeInvitationRelationship->id);
        $this->assertSame(2, DB::table('audit_logs')->where('event_type', 'carenetwork.relationship.permission.assigned')
            ->where('subject_id', (string) $activeInvitationRelationship->id)->count());
        $this->assertNotification($patient, InAppNotificationType::InvitationAccepted, "care.invitation.accepted:{$invitation->id}:ACCEPTED");
        $this->assertEqualsCanonicalizing(
            ['health_data.view', 'medications.manage'],
            CareRelationshipPermission::query()->where('care_relationship_id', CareRelationship::query()->where('source_invitation_id', $invitation->id)->value('id'))->pluck('permission_group')->all(),
        );

        [$rejectingPatient, $rejectingProfile] = $this->patient();
        $rejectingCaregiver = $this->caregiver();
        Auth::login($rejectingPatient);
        $rejectedInvitation = app(CareInvitationManager::class)->create(
            (int) $rejectingPatient->id,
            (int) $rejectingProfile->id,
            (string) $rejectingCaregiver->email,
            ['health_data.view'],
        );
        $this->assertAudit('carenetwork.invitation.created', (int) $rejectingPatient->id, 'care_invitation', (int) $rejectedInvitation->id);
        Auth::login($rejectingCaregiver);
        app(CareInvitationManager::class)->respond((int) $rejectingCaregiver->id, (int) $rejectedInvitation->id, false);
        $this->assertAudit('carenetwork.invitation.rejected', (int) $rejectingCaregiver->id, 'care_invitation', (int) $rejectedInvitation->id);
        $this->assertNotification($rejectingPatient, InAppNotificationType::InvitationRejected, "care.invitation.rejected:{$rejectedInvitation->id}:REJECTED");

        [$representedPatient, $representedProfile] = $this->patient();
        $representative = $this->caregiver();
        AuthorizedRepresentativeAssignment::query()->create([
            'patient_profile_id' => $representedProfile->id,
            'representative_user_id' => $representative->id,
            'assigned_by_user_id' => $representative->id,
            'assigned_at' => now(),
        ]);
        $requestingCaregiver = $this->caregiver();
        Auth::login($requestingCaregiver);
        $request = app(CaregiverRequestManager::class)->create((int) $requestingCaregiver->id, (string) $representedPatient->email);
        $this->assertAudit('carenetwork.connection_request.created', (int) $requestingCaregiver->id, 'care_invitation', (int) $request->id);
        $this->assertNotification($representative, InAppNotificationType::CaregiverRequestCreated, "care.request.created:{$request->id}:created");
        $this->assertSame(0, InAppNotification::query()->where('recipient_account_id', $representedPatient->id)->count());
        Auth::login($representative);
        app(CaregiverRequestManager::class)->respond((int) $representative->id, (int) $request->id, true);
        $approvedRequestRelationship = CareRelationship::query()->where('source_invitation_id', $request->id)->firstOrFail();
        $this->assertAudit('carenetwork.connection_request.approved', (int) $representative->id, 'care_invitation', (int) $request->id);
        $this->assertAudit('carenetwork.relationship.activated', (int) $representative->id, 'care_relationship', (int) $approvedRequestRelationship->id);
        $this->assertSame(count(PermissionGroup::caregiverRequestBasicSet()), DB::table('audit_logs')->where('event_type', 'carenetwork.relationship.permission.assigned')
            ->where('subject_id', (string) $approvedRequestRelationship->id)->count());
        $this->assertNotification($requestingCaregiver, InAppNotificationType::CaregiverRequestApproved, "care.request.approved:{$request->id}:ACCEPTED");
        $this->assertEqualsCanonicalizing(
            PermissionGroup::caregiverRequestBasicSet(),
            CareRelationshipPermission::query()->where('care_relationship_id', CareRelationship::query()->where('source_invitation_id', $request->id)->value('id'))->pluck('permission_group')->all(),
        );

        [$directPatient] = $this->patient();
        $rejectingRequester = $this->caregiver();
        Auth::login($rejectingRequester);
        $pending = app(CaregiverRequestManager::class)->create((int) $rejectingRequester->id, (string) $directPatient->email);
        $this->assertAudit('carenetwork.connection_request.created', (int) $rejectingRequester->id, 'care_invitation', (int) $pending->id);
        $this->assertNotification($directPatient, InAppNotificationType::CaregiverRequestCreated, "care.request.created:{$pending->id}:created");
        Auth::login($directPatient);
        app(CaregiverRequestManager::class)->respond((int) $directPatient->id, (int) $pending->id, false);
        $this->assertAudit('carenetwork.connection_request.rejected', (int) $directPatient->id, 'care_invitation', (int) $pending->id);
        $this->assertNotification($rejectingRequester, InAppNotificationType::CaregiverRequestRejected, "care.request.rejected:{$pending->id}:REJECTED");

        $activeRelationship = $this->relationship($patientProfile, $this->caregiver());
        Auth::login($patient);
        app(CareRelationshipManager::class)->terminate((int) $patient->id, (int) $activeRelationship->id);
        $this->assertAudit('carenetwork.relationship.terminated', (int) $patient->id, 'care_relationship', (int) $activeRelationship->id);
        $this->assertNotification($patient, InAppNotificationType::RelationshipTerminated, "care.relationship.terminated:{$activeRelationship->id}");
        $this->assertNotification(User::query()->findOrFail($activeRelationship->caregiver_user_id), InAppNotificationType::RelationshipTerminated, "care.relationship.terminated:{$activeRelationship->id}");
        $this->assertSame(CareRelationshipStatus::Terminated->value, $activeRelationship->fresh()->status);

        $representative = $this->caregiver();
        $accountlessProfile = $this->accountlessPatient($representative);
        AuthorizedRepresentativeAssignment::query()->create([
            'patient_profile_id' => $accountlessProfile->id,
            'representative_user_id' => $representative->id,
            'assigned_by_user_id' => $representative->id,
            'assigned_at' => now(),
        ]);
        $accountlessCaregiver = $this->caregiver();
        $accountlessRelationship = $this->relationship($accountlessProfile, $accountlessCaregiver);
        Auth::login($representative);
        app(CareRelationshipManager::class)->terminate((int) $representative->id, (int) $accountlessRelationship->id);
        $this->assertAudit('carenetwork.relationship.terminated', (int) $representative->id, 'care_relationship', (int) $accountlessRelationship->id);
        $this->assertNotification($representative, InAppNotificationType::RelationshipTerminated, "care.relationship.terminated:{$accountlessRelationship->id}");
        $this->assertNotification($accountlessCaregiver, InAppNotificationType::RelationshipTerminated, "care.relationship.terminated:{$accountlessRelationship->id}");
        $this->assertDatabaseHas('care_relationships', ['id' => $accountlessRelationship->id, 'status' => CareRelationshipStatus::Terminated->value]);
        InAppNotification::query()->each(fn (InAppNotification $notification) => $this->assertSame([], $notification->payload));
    }

    /** @return array{User, PatientProfile} */
    private function patient(): array
    {
        $owner = User::factory()->create();
        $profile = PersonalProfile::query()->create([
            'user_id' => $owner->id,
            'full_name' => 'WP07 Patient',
            'date_of_birth' => '1950-01-01',
            'gender' => 'female',
            'profile_completion_status' => 'incomplete',
        ]);
        $roles = app(InitialRoleSelectionContract::class);
        $roles->replaceForProfile((int) $profile->id, ['patient']);
        DB::transaction(function () use ($profile, $roles): void {
            $locked = PersonalProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            if (! $roles->hasValidInitialSelectionForCompletion((int) $locked->id)) {
                throw new \LogicException('Patient fixture role selection was not valid.');
            }
            $locked->forceFill(['profile_completion_status' => 'complete'])->save();
        });

        return [$owner, PatientProfile::query()->create([
            'personal_profile_id' => $profile->id,
            'patient_number' => str_pad((string) $profile->id, 10, '0', STR_PAD_LEFT),
            'created_by_user_id' => $owner->id,
        ])];
    }

    private function accountlessPatient(User $creator): PatientProfile
    {
        $profile = PersonalProfile::query()->create([
            'user_id' => null,
            'full_name' => 'WP07 Accountless Patient',
            'date_of_birth' => '1950-01-01',
            'gender' => 'female',
            'profile_completion_status' => 'incomplete',
        ]);
        $roles = app(InitialRoleSelectionContract::class);
        $roles->replaceForProfile((int) $profile->id, ['patient']);
        DB::transaction(function () use ($profile): void {
            $locked = PersonalProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $locked->forceFill(['profile_completion_status' => 'complete'])->save();
        });

        return PatientProfile::query()->create([
            'personal_profile_id' => $profile->id,
            'patient_number' => str_pad((string) $profile->id, 10, '0', STR_PAD_LEFT),
            'created_by_user_id' => $creator->id,
        ]);
    }

    private function caregiver(): User
    {
        $account = User::factory()->create();
        $profile = PersonalProfile::query()->create([
            'user_id' => $account->id,
            'full_name' => 'WP07 Caregiver',
            'date_of_birth' => '1990-01-01',
            'gender' => 'female',
            'profile_completion_status' => 'incomplete',
        ]);
        $roles = app(InitialRoleSelectionContract::class);
        $roles->replaceForProfile((int) $profile->id, ['caregiver']);
        DB::transaction(function () use ($profile, $roles): void {
            $locked = PersonalProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            if (! $roles->hasValidInitialSelectionForCompletion((int) $locked->id)) {
                throw new \LogicException('Caregiver fixture role selection was not valid.');
            }
            $locked->forceFill(['profile_completion_status' => 'complete'])->save();
        });
        CaregiverProfile::query()->create(['personal_profile_id' => $profile->id]);

        return $account;
    }

    private function relationship(PatientProfile $patient, User $caregiver): CareRelationship
    {
        return CareRelationship::query()->create([
            'patient_profile_id' => $patient->id,
            'caregiver_user_id' => $caregiver->id,
            'status' => CareRelationshipStatus::Active->value,
            'activated_at' => now(),
        ]);
    }

    private function assertNotification(User $recipient, InAppNotificationType $type, string $eventKey): void
    {
        $this->assertSame(1, InAppNotification::query()->where('recipient_account_id', $recipient->id)
            ->where('type', $type->value)->where('event_key', $eventKey)->count(), $eventKey);
        $this->assertSame([], InAppNotification::query()->where('event_key', $eventKey)->firstOrFail()->payload);
    }

    private function assertAudit(string $eventType, int $actorId, string $subjectType, int $subjectId): void
    {
        $this->assertDatabaseHas('audit_logs', [
            'event_type' => $eventType,
            'actor_type' => 'user',
            'actor_id' => $actorId,
            'subject_type' => $subjectType,
            'subject_id' => (string) $subjectId,
        ]);
    }
}
