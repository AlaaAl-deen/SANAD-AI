<?php

namespace App\Modules\AccessControl\Providers;

use App\Modules\AccessControl\Application\DatabasePermissionChecker;
use App\Modules\AccessControl\Console\Commands\BootstrapSystemAdministratorCommand;
use App\Modules\AccessControl\Contracts\PermissionCheckContract;
use Illuminate\Support\ServiceProvider;

class AccessControlServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PermissionCheckContract::class, DatabasePermissionChecker::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([BootstrapSystemAdministratorCommand::class]);
        }
    }
}
