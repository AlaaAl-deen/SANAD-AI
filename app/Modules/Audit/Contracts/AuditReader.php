<?php

namespace App\Modules\Audit\Contracts;

use Illuminate\Support\Collection;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use App\Modules\Audit\Data\AuditHistoryQuery;

interface AuditReader
{
    public function byCorrelationId(string $correlationId, int $limit = 200): Collection;

    public function forSubject(string $subjectType, string|int $subjectId, int $limit = 200): Collection;

    public function forActor(string $actorType, string|int $actorId, int $limit = 200): Collection;

    /** Return bounded administrative history containing only approved safe fields. */
    public function administrativeHistory(AuditHistoryQuery $query): LengthAwarePaginator;
}
