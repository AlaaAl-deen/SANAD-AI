<?php

use App\Modules\CareNetwork\Application\CareRelationshipManager;
use App\Modules\CareNetwork\Domain\CareRelationshipNotActive;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\MySqlTestDatabaseGuard;

$basePath = dirname(__DIR__, 2);
require $basePath.'/vendor/autoload.php';
$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
MySqlTestDatabaseGuard::assertApplicationConfiguration();

[$actorRaw, $relationshipRaw, $prefix, $workerId, $role] = array_pad(array_slice($argv, 1), 5, '');
$actorId = (int) $actorRaw;
$relationshipId = (int) $relationshipRaw;

try {
    if ($actorId < 1 || $relationshipId < 1 || $prefix === '' || $workerId === ''
        || ! in_array($role, ['winner', 'loser'], true)) {
        throw new InvalidArgumentException('Invalid relationship termination worker arguments.');
    }
    if (config('database.default') !== 'mysql_testing') {
        throw new LogicException('Worker default connection is not mysql_testing.');
    }
    $connection = DB::connection();
    if ($connection->getDriverName() !== 'mysql' || $connection->getDatabaseName() !== MySqlTestDatabaseGuard::DATABASE) {
        throw new LogicException('Worker connection is outside the isolated MySQL test database.');
    }
    DB::statement('SET SESSION innodb_lock_wait_timeout = '.($role === 'loser' ? '3' : '20'));
    Auth::loginUsingId($actorId);
    if ((int) Auth::id() !== $actorId) {
        throw new LogicException('Worker could not authenticate its terminating actor.');
    }

    DB::listen(function ($query) use ($prefix, $workerId, $role): void {
        $sql = strtolower(str_replace(['`', '"'], '', $query->sql));
        if ($role === 'winner' && preg_match('/^\s*update\s+care_relationships\s+set\s+/i', $sql) === 1) {
            file_put_contents($prefix.'.relationship-updated.'.$workerId, '1', LOCK_EX);
            $deadline = microtime(true) + 60;
            while (! is_file($prefix.'.release-winner')) {
                if (is_file($prefix.'.abort') || microtime(true) >= $deadline) {
                    throw new RuntimeException('Winning termination transaction barrier timed out.');
                }
                usleep(10_000);
            }
        }
    });

    $connectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS connection_id')->connection_id;
    file_put_contents($prefix.'.ready.'.$workerId, json_encode(['connection_id' => $connectionId], JSON_THROW_ON_ERROR), LOCK_EX);
    $startDeadline = microtime(true) + 30;
    while (! is_file($prefix.'.start.'.$workerId)) {
        if (is_file($prefix.'.abort') || microtime(true) >= $startDeadline) {
            throw new RuntimeException('Termination worker start barrier timed out.');
        }
        usleep(10_000);
    }

    $terminate = static fn () => $app->make(CareRelationshipManager::class)->terminate($actorId, $relationshipId);
    try {
        $relationship = $terminate();
        $result = ['status' => 'terminated', 'relationship_status' => $relationship->status];
    } catch (CareRelationshipNotActive) {
        $result = ['status' => 'not_active'];
    } catch (QueryException $exception) {
        $mysqlError = (int) ($exception->errorInfo[1] ?? 0);
        $sql = $exception->getSql();
        $bindings = $exception->getBindings();
        if ($role !== 'loser' || $mysqlError !== 1205 || ! str_contains(strtolower($sql), 'care_connection_pairs')) {
            throw $exception;
        }
        if (DB::transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new LogicException('The lock-timeout attempt left a transaction open.');
        }
        file_put_contents($prefix.'.pair-lock-timeout.'.$workerId, json_encode([
            'mysql_error_number' => $mysqlError,
            'sql' => $sql,
            'bindings' => $bindings,
            'transaction_closed' => true,
        ], JSON_THROW_ON_ERROR), LOCK_EX);

        $retryDeadline = microtime(true) + 30;
        while (! is_file($prefix.'.retry-loser')) {
            if (is_file($prefix.'.abort') || microtime(true) >= $retryDeadline) {
                throw new RuntimeException('Losing termination retry barrier timed out.');
            }
            usleep(10_000);
        }

        try {
            $relationship = $terminate();
            $result = ['status' => 'unexpectedly_terminated', 'relationship_status' => $relationship->status];
        } catch (CareRelationshipNotActive) {
            $result = ['status' => 'not_active'];
        }
        $result['first_attempt_lock_timeout'] = true;
        $result['first_attempt_transaction_closed'] = true;
        $result['first_attempt_sql'] = $sql;
        $result['first_attempt_bindings'] = $bindings;
    }

    if ($role === 'winner' && ($result['status'] ?? null) === 'terminated') {
        file_put_contents($prefix.'.winner-committed.'.$workerId, '1', LOCK_EX);
    }
    $result['transaction_closed'] = DB::transactionLevel() === 0 && ! $connection->getPdo()->inTransaction();
    if (! $result['transaction_closed']) {
        throw new LogicException('Termination worker left a transaction open.');
    }
    $result['worker_id'] = $workerId;
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL);
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, json_encode(['status' => 'unexpected_failure', 'exception' => $exception::class, 'code' => is_numeric($exception->getCode()) ? (int) $exception->getCode() : 0], JSON_THROW_ON_ERROR).PHP_EOL);
    exit(1);
}
