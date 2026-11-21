<?php

namespace App\Modules\MedicationAdherence\Providers;

use App\Modules\MedicationAdherence\Console\Commands\ProcessMedicationAdherence;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

final class MedicationAdherenceServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'medication-adherence');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
        if ($this->app->runningInConsole()) {
            $this->commands([ProcessMedicationAdherence::class]);
        }
        $this->app->afterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('medication-adherence:process')->everyMinute()->withoutOverlapping();
        });
    }
}
