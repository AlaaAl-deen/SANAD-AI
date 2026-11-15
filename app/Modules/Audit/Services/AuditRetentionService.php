<?php

namespace App\Modules\Audit\Services;

use App\Modules\Audit\Data\AuditPurgeResult;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Deletes expired security audit records that are not under an active hold.
 *
 * Selection is limited to rows with a non-null retain_until. Medical,
 * operational, and general records are never selected. Active holds are
 * re-checked under a row lock inside each transaction, and released hold
 * rows are deleted before their audit rows so ON DELETE RESTRICT is honored.
 */
class AuditRetentionService
{
    private const MAX_CHUNK = 5000;

    public function purge(bool $dryRun = false, int $chunk = 500): AuditPurgeResult
    {
        $chunk = max(1, min($chunk, self::MAX_CHUNK));
        $cutoff = Carbon::now('UTC');

        $logsDeleted = 0;
        $holdsDeleted = 0;
        $heldSkipped = 0;
        $lastId = 0;

        while (true) {
            $ids = DB::table('audit_logs')
                ->where('category', 'security')
                ->whereNotNull('retain_until')
                ->where('retain_until', '<=', $cutoff)
                ->where('id', '>', $lastId)
                ->orderBy('id')
                ->limit($chunk)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            $lastId = (int) max($ids);

            $counts = $dryRun
                ? $this->countChunk($ids)
                : $this->purgeChunk($ids);

            $logsDeleted += $counts['logs'];
            $holdsDeleted += $counts['holds'];
            $heldSkipped += $counts['held'];
        }

        return new AuditPurgeResult($logsDeleted, $holdsDeleted, $heldSkipped, $dryRun);
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return array{logs: int, holds: int, held: int}
     */
    private function countChunk(array $ids): array
    {
        $eligible = $this->eligibleIds($ids, lock: false);

        $holds = DB::table('audit_retention_holds')
            ->whereIn('audit_log_id', $eligible)
            ->whereNotNull('released_at')
            ->count();

        return [
            'logs' => count($eligible),
            'holds' => $holds,
            'held' => count($ids) - count($eligible),
        ];
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return array{logs: int, holds: int, held: int}
     */
    private function purgeChunk(array $ids): array
    {
        return DB::transaction(function () use ($ids): array {
            $eligible = $this->eligibleIds($ids, lock: true);

            if ($eligible === []) {
                return ['logs' => 0, 'holds' => 0, 'held' => count($ids)];
            }

            $holds = DB::table('audit_retention_holds')
                ->whereIn('audit_log_id', $eligible)
                ->whereNotNull('released_at')
                ->delete();

            $logs = DB::table('audit_logs')
                ->whereIn('id', $eligible)
                ->delete();

            return [
                'logs' => $logs,
                'holds' => $holds,
                'held' => count($ids) - count($eligible),
            ];
        });
    }

    /**
     * Re-check eligibility inside the transaction and lock the selected rows.
     *
     * @param  array<int, int|string>  $ids
     * @return array<int, int|string>
     */
    private function eligibleIds(array $ids, bool $lock): array
    {
        $query = DB::table('audit_logs')
            ->whereIn('id', $ids)
            ->where('category', 'security')
            ->whereNotExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('audit_retention_holds')
                    ->whereColumn('audit_retention_holds.audit_log_id', 'audit_logs.id')
                    ->whereNull('audit_retention_holds.released_at');
            });

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->pluck('id')->all();
    }
}
