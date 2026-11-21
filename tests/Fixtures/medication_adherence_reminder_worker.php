<?php

use App\Modules\MedicationAdherence\Application\DoseOccurrenceManager;
use App\Modules\Notifications\Application\InAppNotificationWriter;
use App\Modules\Notifications\Contracts\InAppNotificationDispatcher;
use App\Modules\Notifications\Domain\InAppNotificationType;
use App\Modules\UserManagement\Contracts\PatientAuthorizationProfileContract;
use App\Modules\UserManagement\Data\CaregiverNetworkSummary;
use App\Modules\UserManagement\Data\PatientNetworkSummary;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\MySqlTestDatabaseGuard;

$basePath = dirname(__DIR__, 2);
require $basePath.'/vendor/autoload.php';
$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
MySqlTestDatabaseGuard::assertApplicationConfiguration();

[$mode, $barrierPrefix, $workerId, $patientIdRaw, $recipientIdRaw] = array_pad(array_slice($argv, 1), 5, '');

try {
    if (! in_array($mode, ['normal', 'interrupt'], true) || $barrierPrefix === '' || $workerId === '') {
        throw new InvalidArgumentException('Invalid adherence worker arguments.');
    }
    if (config('database.default') !== 'mysql_testing'
        || DB::connection()->getDatabaseName() !== MySqlTestDatabaseGuard::DATABASE) {
        throw new LogicException('Adherence worker is outside the isolated MySQL test database.');
    }

    if ($mode === 'interrupt') {
        $app->instance(InAppNotificationDispatcher::class, new class($barrierPrefix.'.dispatching') implements InAppNotificationDispatcher
        {
            public function __construct(private readonly string $marker) {}

            public function dispatch(int $recipientAccountId, InAppNotificationType $type, string $eventKey): bool
            {
                file_put_contents($this->marker, json_encode([
                    'recipient_account_id' => $recipientAccountId,
                    'type' => $type->value,
                    'event_key' => $eventKey,
                ], JSON_THROW_ON_ERROR), LOCK_EX);
                exit(86);
            }
        });
    } else {
        $patientId = (int) $patientIdRaw;
        $recipientId = (int) $recipientIdRaw;
        if ($patientId < 1 || $recipientId < 1) {
            throw new InvalidArgumentException('Invalid concurrent recipient arguments.');
        }
        $app->instance(PatientAuthorizationProfileContract::class, new class($patientId, $recipientId, $barrierPrefix.'.resolved.'.$workerId) implements PatientAuthorizationProfileContract
        {
            public function __construct(private readonly int $patientId, private readonly int $recipientId, private readonly string $marker) {}

            public function patientSummary(int $patientProfileId): ?PatientNetworkSummary
            {
                file_put_contents($this->marker, 'resolved', LOCK_EX);

                return $patientProfileId === $this->patientId
                    ? new PatientNetworkSummary($this->patientId, $this->recipientId, 'Patient')
                    : null;
            }

            public function eligiblePatientSummaryForAccount(int $userId): ?PatientNetworkSummary { return null; }
            public function patientSummariesForAccount(int $userId): array { return []; }
            public function eligibleCaregiverSummary(int $userId): ?CaregiverNetworkSummary { return null; }
            public function caregiverDisplayName(int $userId): ?string { return null; }
            public function currentAuthorizedRepresentativeAccountId(int $patientProfileId): ?int { return null; }
            public function patientProfileIdsForRepresentative(int $representativeUserId): array { return []; }
        });
        $writer = $app->make(InAppNotificationWriter::class);
        $app->instance(InAppNotificationDispatcher::class, new class($writer, $barrierPrefix.'.dispatch.'.$workerId) implements InAppNotificationDispatcher
        {
            public function __construct(private readonly InAppNotificationWriter $writer, private readonly string $marker) {}

            public function dispatch(int $recipientAccountId, InAppNotificationType $type, string $eventKey): bool
            {
                file_put_contents($this->marker, 'dispatching', LOCK_EX);
                usleep(300_000);

                return $this->writer->dispatch($recipientAccountId, $type, $eventKey);
            }
        });
        file_put_contents($barrierPrefix.'.ready.'.$workerId, 'ready', LOCK_EX);
        $deadline = microtime(true) + 30;
        while (! is_file($barrierPrefix.'.start')) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Adherence worker start barrier timed out.');
            }
            usleep(10_000);
        }
    }

    $app->make(DoseOccurrenceManager::class)->process();
    fwrite(STDOUT, json_encode(['status' => 'processed', 'transaction_closed' => DB::transactionLevel() === 0], JSON_THROW_ON_ERROR).PHP_EOL);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage().PHP_EOL);
    exit(1);
}
