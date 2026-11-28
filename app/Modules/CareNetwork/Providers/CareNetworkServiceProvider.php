<?php

namespace App\Modules\CareNetwork\Providers;

use App\Modules\CareNetwork\Application\AuthorizedRepresentativeChecker;
use App\Modules\CareNetwork\Application\ActiveLinkedPatientReferenceReader;
use App\Modules\CareNetwork\Application\CaregiverRequestManager;
use App\Modules\CareNetwork\Application\CareRelationshipAccessChecker;
use App\Modules\CareNetwork\Application\PendingPairRequestCoordinator;
use App\Modules\CareNetwork\Console\Commands\ExpireCareInvitations;
use App\Modules\CareNetwork\Contracts\AuthorizedRepresentativeCheckContract;
use App\Modules\CareNetwork\Contracts\ActiveLinkedPatientReferenceContract;
use App\Modules\CareNetwork\Contracts\CareRelationshipAccessContract;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Contracts\PendingPairRequestCoordinatorContract;
use App\Modules\CareNetwork\Events\CareInvitationCreated;
use App\Modules\CareNetwork\Events\CareInvitationResponded;
use App\Modules\CareNetwork\Events\CareRelationshipTerminated;
use App\Modules\CareNetwork\Listeners\RecordCareNetworkAuditEvent;
use App\Modules\CareNetwork\Listeners\AssignPrimaryCaregiverRelationship;
use App\Modules\UserManagement\Events\PatientProfileCreatedOnBehalf;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class CareNetworkServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CaregiverRequestManager::class);
        $this->app->singleton(CareRelationshipManager::class);
        $this->app->bind(AuthorizedRepresentativeCheckContract::class, AuthorizedRepresentativeChecker::class);
        $this->app->bind(ActiveLinkedPatientReferenceContract::class, ActiveLinkedPatientReferenceReader::class);
        $this->app->bind(CareRelationshipAccessContract::class, CareRelationshipAccessChecker::class);
        $this->app->bind(PatientDataAccessContract::class, CareRelationshipAccessChecker::class);
        $this->app->bind(PendingPairRequestCoordinatorContract::class, PendingPairRequestCoordinator::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'care-network');
        Event::listen(CareInvitationCreated::class, [RecordCareNetworkAuditEvent::class, 'invitationCreated']);
        Event::listen(CareInvitationResponded::class, [RecordCareNetworkAuditEvent::class, 'invitationResponded']);
        Event::listen(CareRelationshipTerminated::class, [RecordCareNetworkAuditEvent::class, 'relationshipTerminated']);
        Event::listen(PatientProfileCreatedOnBehalf::class, AssignPrimaryCaregiverRelationship::class);

        if ($this->app->runningInConsole()) {
            $this->commands([ExpireCareInvitations::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('care-network:expire-invitations')->hourly()->withoutOverlapping();
        });
    }
}
