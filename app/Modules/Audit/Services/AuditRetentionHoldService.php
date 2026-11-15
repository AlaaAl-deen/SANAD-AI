<?php

namespace App\Modules\Audit\Services;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Models\AuditRetentionHold;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Current-state retention holds (U-38 Option A).
 *
 * A hold protects an audit log from retention purge. Placing a hold on a log
 * that already has a row updates that row; re-applying after release
 * overwrites the earlier reason, operator, and timestamps. Hold operations
 * never modify audit_logs and write identifiers-only operational logs.
 */
class AuditRetentionHoldService
{
    private const MAX_REASON_LENGTH = 2000;

    public function place(int $auditLogId, string $reason, ?int $operatorUserId = null): AuditRetentionHold
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('A retention hold reason is required.');
        }

        if (mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('A retention hold reason must not exceed 2,000 characters.');
        }

        if ($operatorUserId !== null && $operatorUserId < 1) {
            throw new InvalidArgumentException('The operator ID must be a positive integer.');
        }

        if (! AuditLog::query()->whereKey($auditLogId)->exists()) {
            throw new InvalidArgumentException('The audit log does not exist.');
        }

        $hold = AuditRetentionHold::query()->firstOrNew(['audit_log_id' => $auditLogId]);

        $hold->reason = $reason;
        $hold->placed_by_user_id = $operatorUserId;
        $hold->placed_at = Carbon::now('UTC');
        $hold->released_by_user_id = null;
        $hold->released_at = null;
        $hold->save();

        $this->log('audit.hold.placed', $auditLogId, (int) $hold->id, $operatorUserId);

        return $hold;
    }

    public function release(int $holdId, ?int $operatorUserId = null): AuditRetentionHold
    {
        if ($operatorUserId !== null && $operatorUserId < 1) {
            throw new InvalidArgumentException('The operator ID must be a positive integer.');
        }

        $hold = AuditRetentionHold::query()->find($holdId);

        if ($hold === null) {
            throw new InvalidArgumentException('The retention hold does not exist.');
        }

        if ($hold->released_at !== null) {
            return $hold;
        }

        $hold->released_at = Carbon::now('UTC');
        $hold->released_by_user_id = $operatorUserId;
        $hold->save();

        $this->log('audit.hold.released', (int) $hold->audit_log_id, (int) $hold->id, $operatorUserId);

        return $hold;
    }

    public function activeFor(int $auditLogId): ?AuditRetentionHold
    {
        return AuditRetentionHold::query()
            ->where('audit_log_id', $auditLogId)
            ->active()
            ->first();
    }

    private function log(string $event, int $auditLogId, int $holdId, ?int $operatorUserId): void
    {
        Log::channel(config('audit.operations_channel', 'operations'))->info($event, [
            'audit_log_id' => $auditLogId,
            'hold_id' => $holdId,
            'operator_user_id' => $operatorUserId,
        ]);
    }
}
