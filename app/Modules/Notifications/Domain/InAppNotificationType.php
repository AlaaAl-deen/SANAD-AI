<?php

namespace App\Modules\Notifications\Domain;

enum InAppNotificationType: string
{
    case InvitationCreated = 'care.invitation.created';
    case InvitationAccepted = 'care.invitation.accepted';
    case InvitationRejected = 'care.invitation.rejected';
    case CaregiverRequestCreated = 'care.request.created';
    case CaregiverRequestApproved = 'care.request.approved';
    case CaregiverRequestRejected = 'care.request.rejected';
    case RelationshipTerminated = 'care.relationship.terminated';

    public function title(): string
    {
        return __("notifications::in_app.types.{$this->translationKey()}.title");
    }

    public function message(): string
    {
        return __("notifications::in_app.types.{$this->translationKey()}.message");
    }

    public function actionRoute(): ?string
    {
        return match ($this) {
            self::InvitationCreated => 'care-network.invitations.incoming',
            self::CaregiverRequestCreated => 'care-network.requests.incoming',
            self::RelationshipTerminated => 'care-network.relationships.index',
            default => null,
        };
    }

    private function translationKey(): string
    {
        return match ($this) {
            self::InvitationCreated => 'invitation_created',
            self::InvitationAccepted => 'invitation_accepted',
            self::InvitationRejected => 'invitation_rejected',
            self::CaregiverRequestCreated => 'caregiver_request_created',
            self::CaregiverRequestApproved => 'caregiver_request_approved',
            self::CaregiverRequestRejected => 'caregiver_request_rejected',
            self::RelationshipTerminated => 'relationship_terminated',
        };
    }
}
