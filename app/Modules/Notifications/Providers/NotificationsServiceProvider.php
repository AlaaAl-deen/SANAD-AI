<?php

namespace App\Modules\Notifications\Providers;

use App\Modules\Notifications\Contracts\AuthenticationEmailDispatcher;
use App\Modules\Notifications\Services\QueuedAuthenticationEmailDispatcher;
use Illuminate\Support\ServiceProvider;

class NotificationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(
            AuthenticationEmailDispatcher::class,
            QueuedAuthenticationEmailDispatcher::class,
        );
    }

    public function boot(): void
    {
        $this->loadViewsFrom(
            __DIR__.'/../Resources/views',
            'notifications',
        );
    }
}
