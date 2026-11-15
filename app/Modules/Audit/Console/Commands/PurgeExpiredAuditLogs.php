<?php

namespace App\Modules\Audit\Console\Commands;

use App\Modules\Audit\Services\AuditRetentionService;
use App\Support\Observability\CorrelationContext;
use Illuminate\Console\Command;

class PurgeExpiredAuditLogs extends Command
{
    protected $signature = 'audit:purge {--dry-run} {--chunk=500}';

    protected $description = 'Delete expired security audit logs that are not under an active retention hold';

    public function handle(AuditRetentionService $service): int
    {
        $context = $this->laravel->make(CorrelationContext::class);

        return $context->run($context->id(), fn (): int => $this->purge($service));
    }

    private function purge(AuditRetentionService $service): int
    {
        $chunk = filter_var(
            $this->option('chunk'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]],
        );

        if ($chunk === false) {
            $this->error('The chunk size must be a positive integer.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        $result = $service->purge($dryRun, $chunk);

        $this->info($dryRun ? 'Audit purge dry run completed.' : 'Audit purge completed.');
        $this->line("Logs deleted: {$result->logsDeleted}");
        $this->line("Released holds deleted: {$result->holdsDeleted}");
        $this->line("Held logs skipped: {$result->heldSkipped}");

        return self::SUCCESS;
    }
}
