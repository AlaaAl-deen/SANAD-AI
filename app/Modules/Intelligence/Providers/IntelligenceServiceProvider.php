<?php

namespace App\Modules\Intelligence\Providers;

use Illuminate\Support\ServiceProvider;

final class IntelligenceServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
    }
}
