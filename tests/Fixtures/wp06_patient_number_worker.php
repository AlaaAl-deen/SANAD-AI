<?php

use App\Modules\UserManagement\Application\PatientNumberAllocator;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$barrierPrefix = (string) ($argv[1] ?? '');
$workerId = (string) ($argv[2] ?? '');

if ($barrierPrefix === '' || $workerId === '') {
    fwrite(STDERR, "Invalid patient-number worker arguments.\n");
    exit(2);
}

file_put_contents($barrierPrefix.'.ready.'.$workerId, 'ready', LOCK_EX);
$deadline = microtime(true) + 30;

while (! is_file($barrierPrefix.'.release')) {
    if (microtime(true) >= $deadline) {
        fwrite(STDERR, "Patient-number worker barrier timed out.\n");
        exit(3);
    }

    usleep(10_000);
}

try {
    fwrite(STDOUT, $app->make(PatientNumberAllocator::class)->reserve()."\n");
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
    exit(1);
}
