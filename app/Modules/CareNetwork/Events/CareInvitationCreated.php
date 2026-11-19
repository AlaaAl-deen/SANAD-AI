<?php

namespace App\Modules\CareNetwork\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class CareInvitationCreated implements ShouldDispatchAfterCommit
{
    public function __construct(
        public int $invitationId,
        public int $recipientAccountId,
        public string $direction,
        public int $actorAccountId = 0,
        public int $patientProfileId = 0,
        public int $caregiverAccountId = 0,
    ) {}
}
