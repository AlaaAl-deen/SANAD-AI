<?php

namespace App\Modules\Identity\Providers;

use App\Modules\Identity\Application\DatabaseAccountDirectory;
use App\Modules\Identity\Application\PersistedActiveAccountChecker;
use App\Modules\Identity\Console\Commands\PurgeExpiredPendingRegistrations;
use App\Modules\Identity\Contracts\AccountDirectoryContract;
use App\Modules\Identity\Contracts\ActiveAccountContract;
use App\Modules\Identity\Events\AccountReactivated;
use App\Modules\Identity\Events\AccountSuspended;
use App\Modules\Identity\Listeners\AuditAccountStatusChange;
use App\Modules\Identity\Listeners\RevokeSuspendedAccountAccess;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ActiveAccountContract::class, PersistedActiveAccountChecker::class);
        $this->app->bind(AccountDirectoryContract::class, DatabaseAccountDirectory::class);
    }

    public function boot(): void
    {
        Auth::provider('identity-password-reset', function ($app, array $config): EloquentUserProvider {
            return new ActivePasswordResetUserProvider($app->make(Hasher::class), $config['model']);
        });

        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'identity');

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeExpiredPendingRegistrations::class]);
        }

        Event::listen(AccountSuspended::class, RevokeSuspendedAccountAccess::class);
        Event::listen(AccountSuspended::class, AuditAccountStatusChange::class);
        Event::listen(AccountReactivated::class, AuditAccountStatusChange::class);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('identity:purge-expired-pending-registrations')->daily()->withoutOverlapping();
        });
    }
}
