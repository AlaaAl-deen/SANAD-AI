<?php

use App\Modules\CareNetwork\Application\CareInvitationManager;
use App\Modules\CareNetwork\Domain\PendingConnectionConflict;
use App\Modules\CareNetwork\Domain\PendingConnectionConflictReason;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\MySqlTestDatabaseGuard;

$basePath = dirname(__DIR__, 2);
require $basePath.'/vendor/autoload.php';

$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
MySqlTestDatabaseGuard::assertApplicationConfiguration();

$actorId = (int) ($argv[1] ?? 0);
$patientProfileId = (int) ($argv[2] ?? 0);
$caregiverEmail = (string) ($argv[3] ?? '');
$permissionGroups = json_decode((string) ($argv[4] ?? ''), true);
$prefix = (string) ($argv[5] ?? '');
$workerId = (string) ($argv[6] ?? '');

try {
    if ($actorId < 1 || $patientProfileId < 1 || ! is_array($permissionGroups) || $prefix === '' || $workerId === '') {
        throw new InvalidArgumentException('Invalid concurrency worker arguments.');
    }
    if (config('database.default') !== 'mysql_testing') {
        throw new LogicException('Worker default connection is not mysql_testing.');
    }

    $connection = DB::connection();
    if ($connection->getDriverName() !== 'mysql' || $connection->getDatabaseName() !== MySqlTestDatabaseGuard::DATABASE) {
        throw new LogicException('Worker connection is outside the isolated MySQL test database.');
    }

    DB::statement('SET SESSION innodb_lock_wait_timeout = 10');
    Auth::loginUsingId($actorId);
    if ((int) Auth::id() !== $actorId) {
        throw new LogicException('Worker could not authenticate the authorized representative.');
    }

    file_put_contents($prefix.'.ready.'.$workerId, 'ready', LOCK_EX);
    $deadline = microtime(true) + 30;
    while (! is_file($prefix.'.start')) {
        if (is_file($prefix.'.abort') || microtime(true) >= $deadline) {
            throw new RuntimeException('Worker start barrier was aborted or timed out.');
        }
        usleep(10_000);
    }

    try {
        $invitation = $app->make(CareInvitationManager::class)->create(
            $actorId,
            $patientProfileId,
            $caregiverEmail,
            $permissionGroups,
        );
        $result = ['status' => 'created', 'invitation_id' => (int) $invitation->getKey()];
    } catch (PendingConnectionConflict $conflict) {
        if ($conflict->reason !== PendingConnectionConflictReason::PendingRequest) {
            throw $conflict;
        }
        $result = ['status' => 'pending_request_conflict', 'reason' => $conflict->reason->value];
    }

    $result['transaction_closed'] = DB::transactionLevel() === 0 && ! $connection->getPdo()->inTransaction();
    if (! $result['transaction_closed']) {
        throw new LogicException('Application worker left a transaction open.');
    }
    $result['worker_id'] = $workerId;

    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL);
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, json_encode([
        'status' => 'unexpected_failure',
        'exception' => $exception::class,
        'code' => is_numeric($exception->getCode()) ? (int) $exception->getCode() : 0,
    ], JSON_THROW_ON_ERROR).PHP_EOL);
    exit(1);
}
