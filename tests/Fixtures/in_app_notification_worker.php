<?php

use App\Modules\CareNetwork\Domain\RequestDirection;
use App\Modules\CareNetwork\Events\CareInvitationCreated;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\MySqlTestDatabaseGuard;

$basePath = dirname(__DIR__, 2);
require $basePath.'/vendor/autoload.php';

$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
MySqlTestDatabaseGuard::assertApplicationConfiguration();

$recipientId = (int) ($argv[1] ?? 0);
$invitationId = (int) ($argv[2] ?? 0);
$prefix = (string) ($argv[3] ?? '');
$workerId = (string) ($argv[4] ?? '');

try {
    if ($recipientId < 1 || $invitationId < 1 || $prefix === '' || $workerId === '') {
        throw new InvalidArgumentException('Invalid notification worker arguments.');
    }

    $connection = DB::connection();
    MySqlTestDatabaseGuard::assertConnectionUsesTestingConfiguration((string) DB::getDefaultConnection());
    if (config('database.default') !== 'mysql_testing' || $connection->getDriverName() !== 'mysql'
        || $connection->getDatabaseName() !== MySqlTestDatabaseGuard::DATABASE) {
        throw new LogicException('Notification worker is outside the isolated MySQL test database.');
    }

    fwrite(STDOUT, "ready\n");
    fflush(STDOUT);
    $startSignal = fgets(STDIN);
    if ($startSignal !== "start\n") {
        throw new RuntimeException('Notification worker start signal was invalid or timed out.');
    }

    Event::dispatch(new CareInvitationCreated(
        $invitationId,
        $recipientId,
        RequestDirection::Invitation->value,
    ));

    $result = [
        'status' => 'processed',
        'worker_id' => $workerId,
        'transaction_closed' => DB::transactionLevel() === 0 && ! $connection->getPdo()->inTransaction(),
    ];
    if (! $result['transaction_closed']) {
        throw new LogicException('Notification worker left a transaction open.');
    }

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
