<?php

use App\Modules\Identity\Services\RegistrationService;
use App\Modules\Notifications\Contracts\AuthenticationEmailDispatcher;
use App\Modules\Notifications\Data\AuthenticationEmailMessage;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\MySqlTestDatabaseGuard;

$basePath = dirname(__DIR__, 2);
require $basePath.'/vendor/autoload.php';

$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
MySqlTestDatabaseGuard::assertApplicationConfiguration();

$email = $argv[1] ?? '';
DB::connection()->getPdo();
fwrite(STDOUT, "connected\n");
fflush(STDOUT);

if (($argv[2] ?? '') === 'resend') {
    app()->instance(AuthenticationEmailDispatcher::class, new class implements AuthenticationEmailDispatcher
    {
        public function send(AuthenticationEmailMessage $message): void {}
    });

    app(RegistrationService::class)->start($email);
    fwrite(STDOUT, "completed\n");
    exit(0);
}

try {
    DB::table('pending_registrations')->insert([
        'email' => $email,
        'registration_expires_at' => now()->addHours(24),
        'resend_count' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    fwrite(STDOUT, "inserted\n");
    exit(0);
} catch (QueryException) {
    fwrite(STDOUT, "duplicate\n");
    exit(2);
}
