<?php

namespace App\Modules\Audit\Services;

use App\Modules\Audit\Contracts\AuditReader;
use App\Modules\Audit\Models\AuditLog;
use Illuminate\Support\Collection;

/**
 * Internal audit retrieval. No query builder is exposed to callers.
 */
class DatabaseAuditReader implements AuditReader
{
    private const MAX_LIMIT = 500;

    public function byCorrelationId(string $correlationId, int $limit = 200): Collection
    {
        return AuditLog::query()
            ->where('correlation_id', $correlationId)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit($this->limit($limit))
            ->get();
    }

    public function forSubject(string $subjectType, string|int $subjectId, int $limit = 200): Collection
    {
        return AuditLog::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', (string) $subjectId)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit($this->limit($limit))
            ->get();
    }

    public function forActor(string $actorType, string|int $actorId, int $limit = 200): Collection
    {
        return AuditLog::query()
            ->where('actor_type', $actorType)
            ->where('actor_id', $actorId)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit($this->limit($limit))
            ->get();
    }

    private function limit(int $limit): int
    {
        return max(1, min($limit, self::MAX_LIMIT));
    }
}
