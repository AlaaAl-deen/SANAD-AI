<?php

namespace App\Modules\Notifications\Providers;

use App\Modules\CareNetwork\Events\CareInvitationCreated;
use App\Modules\CareNetwork\Events\CareInvitationResponded;
use App\Modules\CareNetwork\Events\CareRelationshipTerminated;
use App\Modules\Notifications\Application\InAppNotificationWriter;
use App\Modules\Notifications\Contracts\AuthenticationEmailDispatcher;
use App\Modules\Notifications\Contracts\InAppNotificationDispatcher;
use App\Modules\Notifications\Application\DatabaseNotificationRecipientRecovery;
use App\Modules\Notifications\Contracts\NotificationRecipientRecoveryContract;
use App\Modules\Notifications\Listeners\HandleCareNetworkNotifications;
use App\Modules\Notifications\Models\InAppNotification;
use App\Modules\Notifications\Services\QueuedAuthenticationEmailDispatcher;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class NotificationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(
            AuthenticationEmailDispatcher::class,
            QueuedAuthenticationEmailDispatcher::class,
        );
        $this->app->bind(InAppNotificationDispatcher::class, InAppNotificationWriter::class);
        $this->app->bind(NotificationRecipientRecoveryContract::class, DatabaseNotificationRecipientRecovery::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(
            __DIR__.'/../Resources/views',
            'notifications',
        );
        $this->loadTranslationsFrom(__DIR__.'/../Resources/lang', 'notifications');

        Event::listen(CareInvitationCreated::class, [HandleCareNetworkNotifications::class, 'invitationCreated']);
        Event::listen(CareInvitationResponded::class, [HandleCareNetworkNotifications::class, 'invitationResponded']);
        Event::listen(CareRelationshipTerminated::class, [HandleCareNetworkNotifications::class, 'relationshipTerminated']);

        View::composer('identity::home', function ($view): void {
            $account = Auth::user();
            $view->with('unreadNotificationCount', $account === null ? 0 : InAppNotification::query()
                ->where('recipient_account_id', (int) $account->getAuthIdentifier())
                ->whereNull('read_at')->count());
        });
    }
}
