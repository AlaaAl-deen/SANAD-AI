<?php

namespace Tests\Feature\Notifications;

use App\Modules\Notifications\Contracts\AuthenticationEmailDispatcher;
use App\Modules\Notifications\Providers\NotificationsServiceProvider;
use App\Modules\Notifications\Services\QueuedAuthenticationEmailDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

class NotificationsContainerTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_provider_is_loaded(): void
    {
        $this->assertArrayHasKey(
            NotificationsServiceProvider::class,
            $this->app->getLoadedProviders(),
        );
    }

    public function test_the_view_namespace_resolves_every_mail_view(): void
    {
        foreach ([
            'notifications::mail.layout',
            'notifications::mail.verification',
            'notifications::mail.password-reset',
            'notifications::mail.text.verification',
            'notifications::mail.text.password-reset',
        ] as $view) {
            $this->assertTrue(view()->exists($view), "View [{$view}] does not resolve.");
        }
    }

    public function test_the_dispatcher_contract_resolves_to_the_queued_dispatcher(): void
    {
        $this->assertInstanceOf(
            QueuedAuthenticationEmailDispatcher::class,
            app(AuthenticationEmailDispatcher::class),
        );
    }

    public function test_no_notification_route_is_registered(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route): bool => str_contains(strtolower($route->uri()), 'notification'));

        $this->assertCount(0, $routes);
    }

    public function test_no_notification_or_delivery_table_exists(): void
    {
        $this->assertFalse(Schema::hasTable('notifications'));
        $this->assertFalse(Schema::hasTable('notification_deliveries'));
    }

    public function test_the_module_does_not_use_the_framework_notifications_channel(): void
    {
        $contents = '';

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(app_path('Modules/Notifications'), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            if ($file->isFile()) {
                $contents .= file_get_contents($file->getPathname())."\n";
            }
        }

        foreach ([
            'Illuminate\Notifications',
            'Notifiable',
            'Notification::',
            'notification_deliveries',
            'read_at',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $contents, "Unexpected [{$forbidden}] in Notifications.");
        }
    }
}
