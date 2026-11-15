<?php

namespace App\Modules\Audit\Console\Commands;

use App\Modules\Audit\Services\AuditRetentionHoldService;
use App\Support\Observability\CorrelationContext;
use Illuminate\Console\Command;
use InvalidArgumentException;

class PlaceAuditRetentionHold extends Command
{
    protected $signature = 'audit:hold {auditLogId} {--reason=} {--actor=}';

    protected $description = 'Place or update a retention hold that protects an audit log from purge';

    public function handle(AuditRetentionHoldService $service): int
    {
        $context = $this->laravel->make(CorrelationContext::class);

        return $context->run($context->id(), fn (): int => $this->place($service));
    }

    private function place(AuditRetentionHoldService $service): int
    {
        $auditLogId = filter_var(
            $this->argument('auditLogId'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]],
        );

        if ($auditLogId === false) {
            $this->error('The audit log ID must be a positive integer.');

            return self::FAILURE;
        }

        $operatorUserId = null;
        $actor = $this->option('actor');

        if ($actor !== null && $actor !== '') {
            $operatorUserId = filter_var($actor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if ($operatorUserId === false) {
                $this->error('The operator ID must be a positive integer.');

                return self::FAILURE;
            }
        }

        try {
            $hold = $service->place($auditLogId, (string) ($this->option('reason') ?? ''), $operatorUserId);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Retention hold {$hold->id} placed on audit log {$auditLogId}.");

        return self::SUCCESS;
    }
}
