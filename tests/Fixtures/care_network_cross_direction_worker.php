<?php

use App\Modules\CareNetwork\Application\CaregiverRequestManager;
use App\Modules\CareNetwork\Application\CareInvitationManager;
use App\Modules\CareNetwork\Domain\PendingConnectionConflict;
use App\Modules\CareNetwork\Domain\PendingConnectionConflictReason;
use App\Modules\Identity\Contracts\AccountDirectoryContract;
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

[$direction, $actorRaw, $patientProfileRaw, $patientEmail, $caregiverRaw, $permissionGroupsRaw, $prefix, $workerId, $role] = array_pad(array_slice($argv, 1), 9, '');
$actorId = (int) $actorRaw;
$patientProfileId = (int) $patientProfileRaw;
$caregiverId = (int) $caregiverRaw;
$permissionGroups = json_decode((string) $permissionGroupsRaw, true);

try {
    if (! in_array($direction, ['invitation', 'caregiver_request'], true) || $actorId < 1 || $patientProfileId < 1
        || $caregiverId < 1 || ! is_array($permissionGroups) || $prefix === '' || $workerId === ''
        || ! in_array($role, ['winner', 'loser'], true)) {
        throw new InvalidArgumentException('Invalid cross-direction worker arguments.');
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
        throw new LogicException('Worker could not authenticate its actor.');
    }

    DB::listen(function ($query) use ($prefix, $workerId, $role): void {
        $sql = strtolower(str_replace(['`', '"'], '', $query->sql));
        if ($role === 'winner' && preg_match('/^\s*update\s+care_connection_pairs\s+set\s+/i', $sql) === 1) {
            file_put_contents($prefix.'.reservation-written.'.$workerId, '1', LOCK_EX);
            $deadline = microtime(true) + 90;
            while (! is_file($prefix.'.release-winner')) {
                if (microtime(true) >= $deadline || is_file($prefix.'.abort')) {
                    throw new RuntimeException('Winner reservation barrier timed out.');
                }
                usleep(10_000);
            }
        }
    });

    $connectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS connection_id')->connection_id;
    file_put_contents($prefix.'.ready.'.$workerId, json_encode(['connection_id' => $connectionId], JSON_THROW_ON_ERROR), LOCK_EX);
    $deadline = microtime(true) + 30;
    while (! is_file($prefix.'.start.'.$workerId)) {
        if (is_file($prefix.'.abort') || microtime(true) >= $deadline) {
            throw new RuntimeException('Worker start barrier timed out.');
        }
        usleep(10_000);
    }

    $invoke = static function () use ($direction, $actorId, $patientProfileId, $patientEmail, $caregiverId, $permissionGroups, $app) {
        if ($direction === 'invitation') {
            $caregiverEmail = $app->make(AccountDirectoryContract::class)->registeredEmailForAccount($caregiverId);
            if (! is_string($caregiverEmail) || $caregiverEmail === '') {
                throw new LogicException('The caregiver email was not available to the isolated worker.');
            }

            return $app->make(CareInvitationManager::class)->create($actorId, $patientProfileId, $caregiverEmail, $permissionGroups);
        }

        return $app->make(CaregiverRequestManager::class)->create($actorId, $patientEmail);
    };

    try {
        $request = $invoke();
        $result = ['status' => 'created', 'request_id' => (int) $request->getKey(), 'direction' => $direction];
    } catch (PendingConnectionConflict $conflict) {
        if ($conflict->reason !== PendingConnectionConflictReason::PendingRequest) {
            throw $conflict;
        }
        $result = ['status' => 'pending_request_conflict', 'reason' => $conflict->reason->value, 'direction' => $direction];
    } catch (QueryException $exception) {
        $mysqlError = (int) ($exception->errorInfo[1] ?? 0);
        $sql = $exception->getSql();
        $bindings = $exception->getBindings();
        $normalizedSql = strtolower(str_replace(['`', '"'], '', $sql));
        if ($role !== 'loser' || $mysqlError !== 1205
            || preg_match('/\b(users|personal_profiles|care_connection_pairs|care_invitations)\b/i', $normalizedSql) !== 1) {
            throw $exception;
        }
        $transactionClosed = DB::transactionLevel() === 0 && ! $connection->getPdo()->inTransaction();
        if (! $transactionClosed) {
            throw new LogicException('The lock-timeout attempt left a transaction open.');
        }
        file_put_contents($prefix.'.lock-wait-observed.'.$workerId, json_encode([
            'mysql_error_number' => $mysqlError,
            'sql' => $sql,
            'bindings' => $bindings,
            'transaction_closed' => true,
        ], JSON_THROW_ON_ERROR), LOCK_EX);

        $retryDeadline = microtime(true) + 30;
        while (! is_file($prefix.'.retry-loser')) {
            if (is_file($prefix.'.abort') || microtime(true) >= $retryDeadline) {
                throw new RuntimeException('Loser retry barrier timed out.');
            }
            usleep(10_000);
        }

        try {
            $request = $invoke();
            $result = ['status' => 'created', 'request_id' => (int) $request->getKey(), 'direction' => $direction];
        } catch (PendingConnectionConflict $retryConflict) {
            if ($retryConflict->reason !== PendingConnectionConflictReason::PendingRequest) {
                throw $retryConflict;
            }
            $result = ['status' => 'pending_request_conflict', 'reason' => $retryConflict->reason->value, 'direction' => $direction];
        }
        $result['first_attempt_lock_timeout'] = true;
        $result['first_attempt_transaction_closed'] = true;
        $result['first_attempt_sql'] = $sql;
        $result['first_attempt_bindings'] = $bindings;
    }

    if ($role === 'winner' && ($result['status'] ?? null) === 'created') {
        file_put_contents($prefix.'.winner-committed.'.$workerId, '1', LOCK_EX);
    }
    $result['transaction_closed'] = DB::transactionLevel() === 0 && ! $connection->getPdo()->inTransaction();
    if (! $result['transaction_closed']) {
        throw new LogicException('Worker left a transaction open.');
    }
    $result['worker_id'] = $workerId;
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL);
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, json_encode(['status' => 'unexpected_failure', 'exception' => $exception::class, 'code' => is_numeric($exception->getCode()) ? (int) $exception->getCode() : 0], JSON_THROW_ON_ERROR).PHP_EOL);
    exit(1);
}
