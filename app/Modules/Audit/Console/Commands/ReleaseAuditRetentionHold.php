<?php

namespace App\Modules\Audit\Console\Commands;

use App\Modules\Audit\Services\AuditRetentionHoldService;
use App\Support\Observability\CorrelationContext;
use Illuminate\Console\Command;
use InvalidArgumentException;

class ReleaseAuditRetentionHold extends Command
{
    protected $signature = 'audit:release {holdId} {--actor=}';

    protected $description = 'Release an active retention hold';

    public function handle(AuditRetentionHoldService $service): int
    {
        $context = $this->laravel->make(CorrelationContext::class);

        return $context->run($context->id(), fn (): int => $this->release($service));
    }

    private function release(AuditRetentionHoldService $service): int
    {
        $holdId = filter_var(
            $this->argument('holdId'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]],
        );

        if ($holdId === false) {
            $this->error('The hold ID must be a positive integer.');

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
            $service->release($holdId, $operatorUserId);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Retention hold {$holdId} is released.");

        return self::SUCCESS;
    }
}
