<?php

namespace App\Modules\CareNetwork\Listeners;

use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditCategory;
use App\Modules\Audit\Data\AuditEvent;
use App\Modules\CareNetwork\Domain\CareRelationshipStatus;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\CareNetwork\Models\CareRelationship;
use App\Modules\CareNetwork\Models\CareRelationshipPermission;
use App\Modules\UserManagement\Events\PatientProfileCreatedOnBehalf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class AssignPrimaryCaregiverRelationship
{
    public function __construct(private readonly AuditRecorder $audit) {}

    public function handle(PatientProfileCreatedOnBehalf $event): void
    {
        $relationship = CareRelationship::query()->firstOrCreate(
            [
                'patient_profile_id' => $event->patientProfileId,
                'caregiver_user_id' => $event->creatorUserId,
            ],
            [
                'status' => CareRelationshipStatus::Active->value,
                'activated_at' => Carbon::now('UTC'),
                'source_invitation_id' => null,
            ],
        );

        if ($relationship->status !== CareRelationshipStatus::Active->value) {
            $relationship->forceFill([
                'status' => CareRelationshipStatus::Active->value,
                'activated_at' => Carbon::now('UTC'),
                'terminated_at' => null,
                'terminated_by_user_id' => null,
            ])->save();
        }

        $assignedGroups = [];
        foreach (PermissionGroup::primaryCaregiverSet() as $permissionGroup) {
            $permission = CareRelationshipPermission::query()->firstOrCreate([
                'care_relationship_id' => $relationship->getKey(),
                'permission_group' => $permissionGroup,
            ]);
            if ($permission->wasRecentlyCreated) {
                $assignedGroups[] = $permissionGroup;
            }
        }

        if (! $relationship->wasRecentlyCreated && $assignedGroups === []) {
            return;
        }

        $occurredAt = Carbon::now('UTC');
        DB::afterCommit(function () use ($event, $relationship, $assignedGroups, $occurredAt): void {
            $this->audit->record(new AuditEvent(
                eventType: 'carenetwork.relationship.primary_caregiver_assigned',
                category: AuditCategory::Operational,
                actorType: AuditEvent::ACTOR_USER,
                actorId: $event->creatorUserId,
                subjectType: 'care_relationship',
                subjectId: (int) $relationship->getKey(),
                occurredAt: $occurredAt->toDateTimeImmutable(),
                metadata: [
                    'component' => 'care_network',
                    'profile_id' => $event->patientProfileId,
                    'caregiver_id' => $event->creatorUserId,
                    'permission_groups' => $assignedGroups,
                    'outcome' => 'active',
                ],
            ));
        });
    }
}
