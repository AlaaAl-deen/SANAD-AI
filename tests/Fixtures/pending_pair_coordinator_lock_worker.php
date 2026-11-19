<?php

use App\Modules\CareNetwork\Contracts\PendingPairRequestCoordinatorContract;
use App\Modules\CareNetwork\Domain\RequestDirection;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\MySqlTestDatabaseGuard;

$basePath = dirname(__DIR__, 2);
require $basePath.'/vendor/autoload.php';

$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
MySqlTestDatabaseGuard::assertApplicationConfiguration();

$role = (string) ($argv[1] ?? '');
$patientProfileId = (int) ($argv[2] ?? 0);
$caregiverUserId = (int) ($argv[3] ?? 0);
$requestId = (int) ($argv[4] ?? 0);
$prefix = (string) ($argv[5] ?? '');

function finishWorker(array $result, int $exitCode = 0): never
{
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL);
    exit($exitCode);
}

function waitForWorkerGate(string $prefix, string $gate, int $seconds): bool
{
    $deadline = microtime(true) + $seconds;
    while (! is_file($prefix.'.'.$gate)) {
        if (is_file($prefix.'.abort') || microtime(true) >= $deadline) {
            return false;
        }
        usleep(10_000);
    }

    return ! is_file($prefix.'.abort');
}

function transactionIsClosed(): bool
{
    return DB::transactionLevel() === 0 && ! DB::connection()->getPdo()->inTransaction();
}

function rollbackWorkerTransaction(): bool
{
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    return transactionIsClosed();
}

try {
    if (! in_array($role, ['holder', 'contender'], true)
        || $patientProfileId < 1
        || $caregiverUserId < 1
        || $requestId < 1
        || $prefix === '') {
        throw new InvalidArgumentException('Invalid pair-coordinator worker arguments.');
    }
    if (config('database.default') !== 'mysql_testing') {
        throw new LogicException('Worker default connection is not mysql_testing.');
    }

    $connection = DB::connection();
    if ($connection->getDriverName() !== 'mysql' || $connection->getDatabaseName() !== MySqlTestDatabaseGuard::DATABASE) {
        throw new LogicException('Worker connection is outside the isolated MySQL test database.');
    }

    file_put_contents($prefix.'.ready.'.$role, 'ready', LOCK_EX);
    if (! waitForWorkerGate($prefix, 'start.'.$role, 30)) {
        finishWorker(['status' => 'aborted_before_start'], 1);
    }

    $coordinator = $app->make(PendingPairRequestCoordinatorContract::class);
    if ($role === 'holder') {
        DB::beginTransaction();
        try {
            $pair = $coordinator->lockPair($patientProfileId, $caregiverUserId);
            file_put_contents($prefix.'.locked.holder', json_encode(['acquired' => true], JSON_THROW_ON_ERROR), LOCK_EX);

            if (! waitForWorkerGate($prefix, 'release.holder', 30)) {
                rollbackWorkerTransaction();
                finishWorker(['status' => 'holder_aborted', 'transaction_closed' => transactionIsClosed()], 1);
            }

            $coordinator->claim(
                $pair,
                RequestDirection::Invitation->value,
                $requestId,
                Carbon::now('UTC')->addDays(7),
            );
            DB::commit();
            if (! transactionIsClosed()) {
                throw new LogicException('Holder transaction did not close after commit.');
            }

            $result = [
                'status' => 'reservation_committed',
                'request_id' => $requestId,
                'transaction_closed' => transactionIsClosed(),
            ];
            file_put_contents($prefix.'.done.holder', json_encode($result, JSON_THROW_ON_ERROR), LOCK_EX);
            finishWorker($result);
        } catch (Throwable $exception) {
            rollbackWorkerTransaction();
            throw $exception;
        }
    }

    DB::beginTransaction();
    DB::statement('SET SESSION innodb_lock_wait_timeout = 3');
    try {
        $coordinator->lockPair($patientProfileId, $caregiverUserId);
        $closed = rollbackWorkerTransaction();
        finishWorker(['status' => 'unexpectedly_acquired_pair', 'transaction_closed' => $closed], 1);
    } catch (QueryException $exception) {
        $errorNumber = (int) ($exception->errorInfo[1] ?? 0);
        $sql = strtolower(str_replace(['`', '"'], '', $exception->getSql()));
        $sql = preg_replace('/\s+/', ' ', trim($sql)) ?? $sql;
        $bindings = array_map('strval', $exception->getBindings());
        $bindingMatch = isset($bindings[0], $bindings[1])
            && $bindings[0] === (string) $patientProfileId
            && $bindings[1] === (string) $caregiverUserId;
        $pairInsert = preg_match('/^insert\s+ignore\s+into\s+care_connection_pairs\b/', $sql) === 1;
        $pairLockSelect = preg_match('/^select\b.*\bfrom\s+care_connection_pairs\b.*\bfor\s+update\b/s', $sql) === 1;
        $targetsPairOperation = $pairInsert || $pairLockSelect;

        $closed = rollbackWorkerTransaction();
        $evidence = [
            'status' => $errorNumber === 1205 && $targetsPairOperation && $bindingMatch && $closed
                ? 'pair_lock_timeout'
                : 'inconclusive_lock_timeout',
            'mysql_error_number' => $errorNumber,
            'sql' => $sql,
            'targets_pair_operation' => $targetsPairOperation,
            'bindings_match_pair' => $bindingMatch,
            'transaction_closed' => $closed,
        ];
        file_put_contents($prefix.'.pair-timeout.contender', json_encode($evidence, JSON_THROW_ON_ERROR), LOCK_EX);

        if ($evidence['status'] !== 'pair_lock_timeout') {
            finishWorker($evidence, 2);
        }
    }

    if (! waitForWorkerGate($prefix, 'retry.contender', 30)) {
        finishWorker(['status' => 'contender_aborted_before_retry', 'transaction_closed' => transactionIsClosed()], 1);
    }

    DB::beginTransaction();
    try {
        $pair = $coordinator->lockPair($patientProfileId, $caregiverUserId);
        $pending = $coordinator->hasPendingRequest($pair);
        $result = [
            'status' => 'reservation_observed',
            'pending' => $pending,
            'direction' => $pair->pending_request_direction,
            'request_id' => (int) $pair->pending_request_id,
            'first_transaction_closed' => true,
        ];
        DB::rollBack();
        $result['retry_transaction_closed'] = transactionIsClosed();
        if (! $result['retry_transaction_closed']) {
            throw new LogicException('Contender retry transaction did not close.');
        }

        finishWorker($result);
    } catch (Throwable $exception) {
        rollbackWorkerTransaction();
        throw $exception;
    }
} catch (Throwable $exception) {
    if (DB::transactionLevel() > 0) {
        rollbackWorkerTransaction();
    }
    fwrite(STDERR, json_encode([
        'status' => 'unexpected_failure',
        'exception' => $exception::class,
        'code' => is_numeric($exception->getCode()) ? (int) $exception->getCode() : 0,
    ], JSON_THROW_ON_ERROR).PHP_EOL);
    exit(1);
}
