<?php

namespace App\Modules\CareNetwork\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class CareInvitationResponded implements ShouldDispatchAfterCommit
{
    public function __construct(
        public int $invitationId,
        public int $recipientAccountId,
        public string $direction,
        public string $status,
        public ?int $actorAccountId = null,
        public int $patientProfileId = 0,
        public int $caregiverAccountId = 0,
        public ?int $relationshipId = null,
        public array $permissionGroups = [],
    ) {}
}
