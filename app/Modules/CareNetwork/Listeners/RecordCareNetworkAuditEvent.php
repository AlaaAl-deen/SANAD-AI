<?php

namespace App\Modules\CareNetwork\Listeners;

use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditCategory;
use App\Modules\Audit\Data\AuditEvent;
use App\Modules\CareNetwork\Domain\RequestDirection;
use App\Modules\CareNetwork\Events\CareInvitationCreated;
use App\Modules\CareNetwork\Events\CareInvitationResponded;
use App\Modules\CareNetwork\Events\CareRelationshipTerminated;
use Illuminate\Support\Carbon;

final class RecordCareNetworkAuditEvent
{
    public function __construct(private readonly AuditRecorder $recorder) {}

    public function invitationCreated(CareInvitationCreated $event): void
    {
        $caregiverId = $event->caregiverAccountId > 0 ? $event->caregiverAccountId : $event->recipientAccountId;
        $actorId = $event->actorAccountId > 0 ? $event->actorAccountId : null;
        $type = $event->direction === RequestDirection::CaregiverRequest->value
            ? 'carenetwork.connection_request.created'
            : 'carenetwork.invitation.created';

        $this->record($type, $actorId, 'care_invitation', $event->invitationId, $event->patientProfileId, $caregiverId, 'pending');
    }

    public function invitationResponded(CareInvitationResponded $event): void
    {
        $isRequest = $event->direction === RequestDirection::CaregiverRequest->value;
        $type = match ($event->status) {
            'ACCEPTED' => $isRequest ? 'carenetwork.connection_request.approved' : 'carenetwork.invitation.accepted',
            'REJECTED' => $isRequest ? 'carenetwork.connection_request.rejected' : 'carenetwork.invitation.rejected',
            'CANCELLED' => $isRequest ? 'carenetwork.connection_request.cancelled' : 'carenetwork.invitation.cancelled',
            'EXPIRED' => $isRequest ? 'carenetwork.connection_request.expired' : 'carenetwork.invitation.expired',
            default => null,
        };
        if ($type === null) {
            return;
        }

        $actorId = $event->actorAccountId !== null && $event->actorAccountId > 0 ? $event->actorAccountId : null;
        $caregiverId = $event->caregiverAccountId > 0 ? $event->caregiverAccountId : $event->recipientAccountId;
        $this->record($type, $actorId, 'care_invitation', $event->invitationId, $event->patientProfileId, $caregiverId, strtolower($event->status));

        if ($event->status !== 'ACCEPTED' || $event->relationshipId === null) {
            return;
        }

        $this->record('carenetwork.relationship.activated', $actorId, 'care_relationship', $event->relationshipId, $event->patientProfileId, $caregiverId, 'active');
        foreach ($event->permissionGroups as $permissionGroup) {
            if (! is_string($permissionGroup) || $permissionGroup === '') {
                continue;
            }
            $this->record('carenetwork.relationship.permission.assigned', $actorId, 'care_relationship', $event->relationshipId, $event->patientProfileId, $caregiverId, $permissionGroup);
        }
    }

    public function relationshipTerminated(CareRelationshipTerminated $event): void
    {
        $this->recorder->record(new AuditEvent(
            eventType: 'carenetwork.relationship.terminated',
            category: AuditCategory::Operational,
            actorType: AuditEvent::ACTOR_USER,
            actorId: $event->actorAccountId,
            subjectType: 'care_relationship',
            subjectId: $event->relationshipId,
            occurredAt: ($event->occurredAt ?? Carbon::now('UTC')->toDateTimeImmutable()),
            metadata: [
                'component' => 'care_network',
                'profile_id' => $event->patientProfileId,
                'caregiver_id' => $event->caregiverAccountId,
                'status_from' => 'ACTIVE',
                'status_to' => 'TERMINATED',
                'outcome' => 'terminated',
            ],
        ));
    }

    private function record(string $eventType, ?int $actorId, string $subjectType, int $subjectId, int $patientProfileId, int $caregiverId, string $outcome): void
    {
        $this->recorder->record(new AuditEvent(
            eventType: $eventType,
            category: AuditCategory::Operational,
            actorType: $actorId === null ? AuditEvent::ACTOR_SYSTEM : AuditEvent::ACTOR_USER,
            actorId: $actorId,
            subjectType: $subjectType,
            subjectId: $subjectId,
            occurredAt: Carbon::now('UTC')->toDateTimeImmutable(),
            metadata: [
                'component' => 'care_network',
                'profile_id' => $patientProfileId,
                'caregiver_id' => $caregiverId,
                'outcome' => $outcome,
            ],
        ));
    }
}
