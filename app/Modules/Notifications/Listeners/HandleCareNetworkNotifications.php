<?php

namespace App\Modules\Notifications\Listeners;

use App\Modules\CareNetwork\Domain\InvitationStatus;
use App\Modules\CareNetwork\Domain\RequestDirection;
use App\Modules\CareNetwork\Events\CareInvitationCreated;
use App\Modules\CareNetwork\Events\CareInvitationResponded;
use App\Modules\CareNetwork\Events\CareRelationshipTerminated;
use App\Modules\Notifications\Application\InAppNotificationWriter;
use App\Modules\Notifications\Domain\InAppNotificationType;

final class HandleCareNetworkNotifications
{
    public function __construct(private readonly InAppNotificationWriter $notifications) {}

    public function invitationCreated(CareInvitationCreated $event): void
    {
        $type = match ($event->direction) {
            RequestDirection::Invitation->value => InAppNotificationType::InvitationCreated,
            RequestDirection::CaregiverRequest->value => InAppNotificationType::CaregiverRequestCreated,
            default => null,
        };
        if ($type === null) {
            return;
        }

        $this->notifications->write(
            $event->recipientAccountId,
            $type,
            "{$type->value}:{$event->invitationId}:created",
        );
    }

    public function invitationResponded(CareInvitationResponded $event): void
    {
        $type = match ([$event->direction, $event->status]) {
            [RequestDirection::Invitation->value, InvitationStatus::Accepted->value] => InAppNotificationType::InvitationAccepted,
            [RequestDirection::Invitation->value, InvitationStatus::Rejected->value] => InAppNotificationType::InvitationRejected,
            [RequestDirection::CaregiverRequest->value, InvitationStatus::Accepted->value] => InAppNotificationType::CaregiverRequestApproved,
            [RequestDirection::CaregiverRequest->value, InvitationStatus::Rejected->value] => InAppNotificationType::CaregiverRequestRejected,
            default => null,
        };
        if ($type === null) {
            return;
        }

        $this->notifications->write(
            $event->recipientAccountId,
            $type,
            "{$type->value}:{$event->invitationId}:{$event->status}",
        );
    }

    public function relationshipTerminated(CareRelationshipTerminated $event): void
    {
        $patientSideRecipient = $event->patientAccountId ?? $event->currentRepresentativeAccountId;
        foreach (array_unique(array_filter([$patientSideRecipient, $event->caregiverAccountId], static fn (?int $id): bool => $id !== null)) as $recipientId) {
            $this->notifications->write(
                $recipientId,
                InAppNotificationType::RelationshipTerminated,
                "care.relationship.terminated:{$event->relationshipId}",
            );
        }
    }
}
