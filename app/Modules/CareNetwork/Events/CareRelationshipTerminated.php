<?php

namespace App\Modules\CareNetwork\Events;

use DateTimeImmutable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class CareRelationshipTerminated implements ShouldDispatchAfterCommit
{
    public function __construct(
        public int $relationshipId,
        public ?int $patientAccountId,
        public ?int $currentRepresentativeAccountId,
        public int $caregiverAccountId,
        public int $actorAccountId,
        public int $patientProfileId = 0,
        public ?DateTimeImmutable $occurredAt = null,
    ) {}
}
