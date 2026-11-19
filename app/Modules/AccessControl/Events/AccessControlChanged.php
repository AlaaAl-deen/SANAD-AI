<?php

namespace App\Modules\AccessControl\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class AccessControlChanged implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $action,
        public string $subjectType,
        public int|string $subjectId,
        public ?int $actorAccountId,
        public ?string $detail = null,
    ) {}
}
