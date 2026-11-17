<?php

use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$operation = (string) ($argv[1] ?? '');
$profileId = (int) ($argv[2] ?? 0);
$barrierPrefix = (string) ($argv[3] ?? '');

if (! in_array($operation, ['complete', 'replace'], true) || $profileId < 1 || $barrierPrefix === '') {
    fwrite(STDERR, "Invalid worker arguments.\n");
    exit(2);
}

file_put_contents($barrierPrefix.'.ready.'.$operation, 'ready', LOCK_EX);
$deadline = microtime(true) + 25;

while (! is_file($barrierPrefix.'.release')) {
    if (microtime(true) >= $deadline) {
        fwrite(STDERR, "Concurrency worker barrier timed out.\n");
        exit(3);
    }

    usleep(10_000);
}

if ($operation === 'replace') {
    try {
        $app->make(InitialRoleSelectionContract::class)->replaceForProfile($profileId, ['caregiver']);
        fwrite(STDOUT, "replaced\n");
    } catch (ValidationException) {
        fwrite(STDOUT, "rejected_complete\n");
    }

    exit(0);
}

$completed = DB::transaction(function () use ($app, $profileId): bool {
    $profile = PersonalProfile::query()->whereKey($profileId)->lockForUpdate()->firstOrFail();
    $hasInitialSelection = $app->make(InitialRoleSelectionContract::class)
        ->hasValidInitialSelectionForCompletion($profileId);

    if (! $hasInitialSelection) {
        return false;
    }

    $profile->profile_completion_status = 'complete';
    $profile->save();

    return true;
});

fwrite(STDOUT, $completed ? "completed\n" : "incomplete\n");
