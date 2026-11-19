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
            'notifications::in-app.index',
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

    public function test_authenticated_in_app_notification_routes_are_registered(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->map(fn ($route): string => strtolower($route->uri()))
            ->filter(fn (string $uri): bool => str_contains($uri, 'notification'))
            ->sort()->values();

        $this->assertSame([
            'notifications',
            'notifications/read-all',
            'notifications/{notification}/read',
        ], $routes->all());
    }

    public function test_in_app_notification_table_exists_without_delivery_table(): void
    {
        $this->assertTrue(Schema::hasTable('in_app_notifications'));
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
            'Illuminate\Notifications\Notification',
            'Notification::route(',
            'notification_deliveries',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $contents, "Unexpected [{$forbidden}] in Notifications.");
        }
    }
}
