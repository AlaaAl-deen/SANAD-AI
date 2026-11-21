<?php

namespace App\Modules\MedicationManagement\Providers;

use App\Modules\MedicationManagement\Application\MedicationScheduleReader;
use App\Modules\MedicationManagement\Contracts\MedicationScheduleReadContract;
use Illuminate\Support\ServiceProvider;

final class MedicationManagementServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(MedicationScheduleReadContract::class, MedicationScheduleReader::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'medication-management');
        $this->loadTranslationsFrom(__DIR__.'/../Resources/lang', 'medication-management');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
    }
}
