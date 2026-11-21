<?php

use App\Modules\HealthData\Application\HealthReadingManager;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\MySqlTestDatabaseGuard;

$basePath = dirname(__DIR__, 2);
require $basePath.'/vendor/autoload.php';
$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
MySqlTestDatabaseGuard::assertApplicationConfiguration();

[$actorRaw, $readingRaw, $valueRaw, $prefix, $workerId] = array_pad(array_slice($argv, 1), 5, '');
$actorId = (int) $actorRaw;
$readingId = (int) $readingRaw;
$value = (int) $valueRaw;

try {
    if ($actorId < 1 || $readingId < 1 || ! in_array($value, [122, 124], true) || $prefix === '' || $workerId === '') {
        throw new InvalidArgumentException('Invalid HealthData correction worker arguments.');
    }
    if (config('database.default') !== 'mysql_testing' || DB::connection()->getDatabaseName() !== MySqlTestDatabaseGuard::DATABASE) {
        throw new LogicException('Correction worker is outside the isolated MySQL test database.');
    }

    Auth::loginUsingId($actorId);
    if ((int) Auth::id() !== $actorId) {
        throw new LogicException('Correction worker could not authenticate its actor.');
    }

    file_put_contents($prefix.'.ready.'.$workerId, 'ready', LOCK_EX);
    $deadline = microtime(true) + 30;
    while (! is_file($prefix.'.start')) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Correction worker start barrier timed out.');
        }
        usleep(10_000);
    }

    $reading = $app->make(HealthReadingManager::class)->correct(
        Auth::user(), 'blood_pressure', $readingId, ['systolic' => $value],
    );

    fwrite(STDOUT, json_encode([
        'status' => 'success', 'value' => (int) $reading->systolic,
        'transaction_closed' => DB::transactionLevel() === 0,
    ], JSON_THROW_ON_ERROR).PHP_EOL);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage().PHP_EOL);
    exit(1);
}
