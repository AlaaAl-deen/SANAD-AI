<?php

use App\Modules\MedicationManagement\Application\MedicationManager;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\MySqlTestDatabaseGuard;

$basePath = dirname(__DIR__, 2);
require $basePath.'/vendor/autoload.php';
$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
MySqlTestDatabaseGuard::assertApplicationConfiguration();

[$actorRaw, $patientRaw, $medicationRaw, $instructions, $prefix, $workerId] = array_pad(array_slice($argv, 1), 6, '');
$actorId = (int) $actorRaw;
$patientId = (int) $patientRaw;
$medicationId = (int) $medicationRaw;

try {
    if ($actorId < 1 || $patientId < 1 || $medicationId < 1
        || ! in_array($instructions, ['Concurrent instruction A', 'Concurrent instruction B'], true)
        || $prefix === '' || $workerId === '') {
        throw new InvalidArgumentException('Invalid medication update worker arguments.');
    }
    if (config('database.default') !== 'mysql_testing' || DB::connection()->getDatabaseName() !== MySqlTestDatabaseGuard::DATABASE) {
        throw new LogicException('Medication worker is outside the isolated MySQL test database.');
    }

    Auth::loginUsingId($actorId);
    if ((int) Auth::id() !== $actorId) {
        throw new LogicException('Medication worker could not authenticate its actor.');
    }

    file_put_contents($prefix.'.ready.'.$workerId, 'ready', LOCK_EX);
    $deadline = microtime(true) + 30;
    while (! is_file($prefix.'.start')) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Medication worker start barrier timed out.');
        }
        usleep(10_000);
    }

    $record = $app->make(MedicationManager::class)->update(
        Auth::user(), $patientId, $medicationId, ['instructions' => $instructions],
    );

    fwrite(STDOUT, json_encode([
        'status' => 'success', 'instructions' => $record->instructions,
        'transaction_closed' => DB::transactionLevel() === 0,
    ], JSON_THROW_ON_ERROR).PHP_EOL);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage().PHP_EOL);
    exit(1);
}
