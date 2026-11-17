<?php

namespace App\Modules\Audit\Services;

use App\Modules\Audit\Contracts\AuditReader;
use App\Modules\Audit\Data\AuditHistoryQuery;
use App\Modules\Audit\Models\AuditLog;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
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

    public function administrativeHistory(AuditHistoryQuery $query): LengthAwarePaginator
    {
        $builder = AuditLog::query()
            ->select([
                'id',
                'event_type',
                'category',
                'actor_type',
                'actor_id',
                'subject_type',
                'subject_id',
                'metadata',
                'occurred_at',
            ])
            ->orderByDesc('occurred_at')
            ->orderByDesc('id');

        if ($query->from !== null) {
            $builder->where('occurred_at', '>=', $query->from->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        }

        if ($query->to !== null) {
            $builder->where('occurred_at', '<=', $query->to->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        }

        if ($query->eventType !== null) {
            $builder->where('event_type', $query->eventType);
        }

        if ($query->resourceType !== null && $query->resourceId !== null) {
            $builder->where('subject_type', $query->resourceType)->where('subject_id', $query->resourceId);
        }

        return $builder->paginate(min($query->perPage, 100), ['*'], 'page', $query->page);
    }

    private function limit(int $limit): int
    {
        return max(1, min($limit, self::MAX_LIMIT));
    }
}
