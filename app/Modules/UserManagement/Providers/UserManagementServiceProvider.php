<?php

namespace App\Modules\UserManagement\Providers;

use App\Modules\Identity\Events\UserRegistrationCompleted;
use App\Modules\UserManagement\Application\CaregiverProfileManager;
use App\Modules\UserManagement\Application\CareNetworkProfileGateway;
use App\Modules\UserManagement\Application\InitialRoleSelectionManager;
use App\Modules\UserManagement\Application\PatientDirectoryReader;
use App\Modules\UserManagement\Console\Commands\EnsurePersonalProfileCommand;
use App\Modules\UserManagement\Contracts\CaregiverProfileAvailabilityContract;
use App\Modules\UserManagement\Contracts\CareNetworkProfileContract;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Contracts\PatientAuthorizationProfileContract;
use App\Modules\UserManagement\Contracts\PatientDirectoryReadContract;
use App\Modules\UserManagement\Domain\PersonalProfileRepository;
use App\Modules\UserManagement\Events\PatientProfileCreatedOnBehalf;
use App\Modules\UserManagement\Infrastructure\Logging\RegistrationProfileFailureLogger;
use App\Modules\UserManagement\Infrastructure\Persistence\EloquentPersonalProfileRepository;
use App\Modules\UserManagement\Listeners\AssignAuthorizedRepresentative;
use App\Modules\UserManagement\Listeners\CreatePersonalProfileFromRegistration;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Bootstraps the UserManagement module.
 *
 * Module routes, bindings, listeners, and policies are registered here only
 * when an authorized work package introduces them.
 */
class UserManagementServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PersonalProfileRepository::class, EloquentPersonalProfileRepository::class);
        $this->app->bind(InitialRoleSelectionContract::class, InitialRoleSelectionManager::class);
        $this->app->bind(CaregiverProfileAvailabilityContract::class, CaregiverProfileManager::class);
        $this->app->bind(CareNetworkProfileContract::class, CareNetworkProfileGateway::class);
        $this->app->bind(PatientAuthorizationProfileContract::class, CareNetworkProfileGateway::class);
        $this->app->bind(PatientDirectoryReadContract::class, PatientDirectoryReader::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'user-management');
        Event::listen(PatientProfileCreatedOnBehalf::class, AssignAuthorizedRepresentative::class);

        if ($this->app->runningInConsole()) {
            $this->commands([EnsurePersonalProfileCommand::class]);
        }

        Event::listen(UserRegistrationCompleted::class, function (UserRegistrationCompleted $event): void {
            try {
                // Resolve inside the guard: even a container resolution error
                // must not escape after Identity has committed the account.
                $this->app->make(CreatePersonalProfileFromRegistration::class)->handle($event);
            } catch (Throwable $exception) {
                try {
                    $this->app->make(RegistrationProfileFailureLogger::class)->error(
                        eventName: 'usermanagement.personal_profile_registration_provisioning_failed',
                        source: 'identity.registration',
                        userId: $event->user_id > 0 ? $event->user_id : null,
                        occurredAt: $event->occurred_at,
                        exception: $exception,
                        failureCategory: 'profile_provisioning_failed',
                    );
                } catch (Throwable) {
                    // If the logger cannot be resolved either, retain a
                    // minimal structured record without exception details.
                    try {
                        $safeRecord = json_encode([
                            'level' => 'ERROR',
                            'event' => 'usermanagement.personal_profile_registration_provisioning_failed',
                            'context' => [
                                'event_name' => UserRegistrationCompleted::class,
                                'source' => 'identity.registration',
                                'user_id' => $event->user_id > 0 ? $event->user_id : null,
                                'occurred_at' => $event->occurred_at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.u\\Z'),
                                'exception_class' => $exception::class,
                                'failure_category' => 'profile_provisioning_failed',
                            ],
                        ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);

                        if (is_string($safeRecord)) {
                            @error_log($safeRecord);
                        }
                    } catch (Throwable) {
                        // No listener or diagnostics failure may escape the
                        // after-commit registration callback.
                    }
                }
            }
        });
    }
}
