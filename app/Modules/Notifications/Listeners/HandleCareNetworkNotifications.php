<?php

namespace App\Modules\Notifications\Listeners;

use App\Modules\CareNetwork\Domain\InvitationStatus;
use App\Modules\CareNetwork\Domain\RequestDirection;
use App\Modules\CareNetwork\Events\CareInvitationCreated;
use App\Modules\CareNetwork\Events\CareInvitationResponded;
use App\Modules\CareNetwork\Events\CareRelationshipTerminated;
use App\Modules\Notifications\Application\InAppNotificationWriter;
use App\Modules\Notifications\Domain\InAppNotificationType;
use Illuminate\Support\Facades\Log;
use Throwable;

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

        $this->writeSafely($event->recipientAccountId, $type, "{$type->value}:{$event->invitationId}:created");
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

        $this->writeSafely($event->recipientAccountId, $type, "{$type->value}:{$event->invitationId}:{$event->status}");
    }

    public function relationshipTerminated(CareRelationshipTerminated $event): void
    {
        $patientSideRecipient = $event->patientAccountId ?? $event->currentRepresentativeAccountId;
        foreach (array_unique(array_filter([$patientSideRecipient, $event->caregiverAccountId], static fn (?int $id): bool => $id !== null)) as $recipientId) {
            $this->writeSafely(
                $recipientId,
                InAppNotificationType::RelationshipTerminated,
                "care.relationship.terminated:{$event->relationshipId}",
            );
        }
    }

    private function writeSafely(int $recipientAccountId, InAppNotificationType $type, string $eventKey): void
    {
        try {
            $this->notifications->write($recipientAccountId, $type, $eventKey);
        } catch (Throwable $exception) {
            Log::channel(config('audit.operations_channel', 'operations'))->error('notification.in_app.failed', [
                'recipient_account_id' => $recipientAccountId,
                'type' => $type->value,
                'event_key' => $eventKey,
                'exception_class' => $exception::class,
            ]);
        }
    }
}
