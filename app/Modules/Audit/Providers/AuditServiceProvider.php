<?php

namespace App\Modules\Audit\Providers;

use App\Modules\AccessControl\Events\AccessControlChanged;
use App\Modules\Audit\Console\Commands\PlaceAuditRetentionHold;
use App\Modules\Audit\Console\Commands\PurgeExpiredAuditLogs;
use App\Modules\Audit\Console\Commands\ReleaseAuditRetentionHold;
use App\Modules\Audit\Contracts\AttemptedIdentityHasher;
use App\Modules\Audit\Contracts\AuditReader;
use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Listeners\RecordAccessControlChange;
use App\Modules\Audit\Services\DatabaseAuditReader;
use App\Modules\Audit\Services\DatabaseAuditRecorder;
use App\Modules\Audit\Services\FailOpenAuditRecorder;
use App\Modules\Audit\Services\HmacAttemptedIdentityHasher;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AuditServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AttemptedIdentityHasher::class, HmacAttemptedIdentityHasher::class);
        $this->app->bind(AuditReader::class, DatabaseAuditReader::class);

        $this->app->bind(AuditRecorder::class, function (Application $app): AuditRecorder {
            return new FailOpenAuditRecorder(
                $app->make(DatabaseAuditRecorder::class),
            );
        });
    }

    public function boot(): void
    {
        HmacAttemptedIdentityHasher::assertConfigured();
        Event::listen(AccessControlChanged::class, RecordAccessControlChange::class);

        if ($this->app->runningInConsole()) {
            $this->commands([
                PlaceAuditRetentionHold::class,
                ReleaseAuditRetentionHold::class,
                PurgeExpiredAuditLogs::class,
            ]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('audit:purge')
                ->dailyAt((string) config('audit.purge.schedule_time', '02:30'))
                ->withoutOverlapping();
        });
    }
}
