<?php

use App\Modules\UserManagement\Application\EnsurePersonalProfileForUser;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$userId = (int) ($argv[1] ?? 0);
$barrierPrefix = (string) ($argv[2] ?? '');

PersonalProfile::creating(static function () use ($barrierPrefix): void {
    file_put_contents($barrierPrefix.'.ready.'.getmypid(), 'ready', LOCK_EX);
    $deadline = microtime(true) + 20;

    while (! is_file($barrierPrefix.'.release')) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Concurrency test barrier timed out.');
        }

        usleep(10_000);
    }
});

$result = $app->make(EnsurePersonalProfileForUser::class)->execute($userId);
fwrite(STDOUT, $result->value.PHP_EOL);
