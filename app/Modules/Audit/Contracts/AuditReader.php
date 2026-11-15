<?php

namespace App\Modules\Audit\Contracts;

use Illuminate\Support\Collection;

interface AuditReader
{
    public function byCorrelationId(string $correlationId, int $limit = 200): Collection;

    public function forSubject(string $subjectType, string|int $subjectId, int $limit = 200): Collection;

    public function forActor(string $actorType, string|int $actorId, int $limit = 200): Collection;
}
