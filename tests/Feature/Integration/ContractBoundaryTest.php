<?php

namespace Tests\Feature\Integration;

use App\Modules\Audit\Contracts\AttemptedIdentityHasher;
use App\Modules\Audit\Services\HmacAttemptedIdentityHasher;
use App\Modules\Notifications\Contracts\AuthenticationEmailDispatcher;
use App\Modules\Notifications\Data\AuthenticationEmailMessage;
use App\Modules\Notifications\Data\AuthenticationEmailType;
use App\Modules\Notifications\Exceptions\AuthenticationEmailDeliveryException;
use App\Modules\Notifications\Jobs\SendAuthenticationEmail;
use App\Support\Observability\CorrelationContext;
use DateTimeImmutable;
use DateTimeZone;
use FilesystemIterator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Tests\TestCase;

class ContractBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_notifications_does_not_reference_audit_internals(): void
    {
        $this->assertModuleDoesNotContain('Modules/Notifications', [
            'App\Modules\Audit',
            'HmacAttemptedIdentityHasher',
            'DatabaseAuditRecorder',
            'AuditLog',
            'audit_logs',
        ]);
    }

    public function test_audit_does_not_reference_notifications_internals(): void
    {
        $this->assertModuleDoesNotContain('Modules/Audit', [
            'App\Modules\Notifications',
            'AuthenticationEmail',
            'SendAuthenticationEmail',
        ]);
    }

    public function test_audit_uses_only_the_published_access_control_contract_for_authorization(): void
    {
        $this->assertModuleDoesNotContain('Modules/Audit', [
            'App\Modules\Identity',
            'App\Modules\UserManagement',
            'App\Modules\AccessControl\Application',
            'App\Modules\AccessControl\Models',
        ]);
    }

    public function test_user_management_uses_only_public_cross_module_contracts_for_administration(): void
    {
        $this->assertModuleDoesNotContain('Modules/UserManagement', [
            'App\\Modules\\Audit\\Models',
            'App\\Modules\\Audit\\Services',
            'App\\Modules\\AccessControl\\Application',
            'App\\Modules\\AccessControl\\Models',
            'audit_logs',
            "DB::table('roles'",
            "DB::table('permissions'",
        ]);

        $contents = implode("\n", array_values($this->phpFiles(app_path('Modules/UserManagement'))));
        $this->assertStringContainsString('App\\Modules\\Audit\\Contracts\\AuditRecorder', $contents);
        $this->assertStringContainsString('App\\Modules\\AccessControl\\Contracts\\PermissionCheckContract', $contents);
    }

    public function test_identity_uses_public_contracts_and_user_management_is_independent(): void
    {
        $this->assertDirectoryExists(app_path('Modules/Identity'));
        $this->assertDirectoryExists(app_path('Modules/UserManagement'));
        $this->assertDirectoryExists(app_path('Modules/AccessControl'));
        $this->assertModuleDoesNotContain('Modules/Identity', [
            'HmacAttemptedIdentityHasher',
            'DatabaseAuditRecorder',
            'FailOpenAuditRecorder',
            'AuditLog',
            'QueuedAuthenticationEmailDispatcher',
            'App\\Modules\\UserManagement',
            'App\\Modules\\AccessControl',
        ]);
        $this->assertModuleDoesNotContain('Modules/UserManagement', [
            'App\\Modules\\Identity\\Models',
            'App\\Modules\\Identity\\Services',
            'App\\Modules\\Audit\\Models',
            'App\\Modules\\Audit\\Services',
            'App\\Modules\\Notifications\\Jobs',
            'App\\Modules\\Notifications\\Services',
        ]);
    }

    public function test_the_hmac_hasher_is_consumed_only_through_its_contract(): void
    {
        $double = new class implements AttemptedIdentityHasher
        {
            public function hash(string $submittedIdentity): string
            {
                return str_repeat('a', 64);
            }

            public function matches(string $submittedIdentity, string $storedHmac): bool
            {
                return false;
            }
        };

        $this->app->instance(AttemptedIdentityHasher::class, $double);

        $this->assertSame($double, app(AttemptedIdentityHasher::class));
        $this->assertInstanceOf(AttemptedIdentityHasher::class, new HmacAttemptedIdentityHasher);

        $this->assertModuleDoesNotContain('Modules/Notifications', ['AttemptedIdentityHasher']);
    }

    public function test_only_the_audit_module_writes_audit_rows(): void
    {
        foreach ($this->phpFiles(app_path()) as $path => $contents) {
            if (! str_contains($contents, 'audit_logs')) {
                continue;
            }

            $this->assertStringContainsString(
                'app'.DIRECTORY_SEPARATOR.'Modules'.DIRECTORY_SEPARATOR.'Audit',
                $path,
                "Unexpected audit_logs reference outside Audit: {$path}",
            );
        }

        $this->addToAssertionCount(1);
    }

    public function test_only_the_authorized_audit_history_and_in_app_notification_routes_are_registered(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->map(fn ($route): string => strtolower($route->uri()))
            ->filter(fn (string $uri): bool => str_contains($uri, 'audit')
                || str_contains($uri, 'notification')
                || str_contains($uri, 'failed'));

        $this->assertSame([
            'admin/audit-history',
            'notifications',
            'notifications/read-all',
            'notifications/{notification}/read',
        ], $routes->sort()->values()->all());
    }

    public function test_notifications_are_persisted_without_delivery_table(): void
    {
        $this->assertTrue(Schema::hasTable('in_app_notifications'));
        $this->assertFalse(Schema::hasTable('notification_deliveries'));
    }

    public function test_a_notification_failure_writes_no_audit_record(): void
    {
        config(['app.url' => 'https://app.example.test']);

        $pending = Mockery::mock(PendingMail::class);
        $pending->shouldReceive('sendNow')->once()->andThrow(new RuntimeException('transport failed'));

        Mail::shouldReceive('to')->once()->andReturn($pending);

        $message = new AuthenticationEmailMessage(
            type: AuthenticationEmailType::Verification,
            recipient: 'person@example.test',
            actionUrl: 'https://app.example.test/verify-email?token=abc123',
            expiresAt: new DateTimeImmutable('+1 hour', new DateTimeZone('UTC')),
            correlationId: (string) Str::uuid7(),
        );

        try {
            (new SendAuthenticationEmail($message))->handle(app(CorrelationContext::class));
        } catch (AuthenticationEmailDeliveryException) {
            // Expected: the job rethrows the sanitized exception for retry.
        }

        $this->assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_the_dispatcher_contract_has_no_identity_dependency(): void
    {
        $reflection = new \ReflectionClass(AuthenticationEmailDispatcher::class);
        $parameter = $reflection->getMethod('send')->getParameters()[0];
        $type = $parameter->getType();

        $this->assertInstanceOf(\ReflectionNamedType::class, $type);
        $this->assertSame(AuthenticationEmailMessage::class, $type->getName());
        $this->assertSame('App\Modules\Notifications\Contracts', $reflection->getNamespaceName());
    }

    /**
     * @param  list<string>  $forbidden
     */
    private function assertModuleDoesNotContain(string $relativePath, array $forbidden): void
    {
        foreach ($this->phpFiles(app_path($relativePath)) as $path => $contents) {
            foreach ($forbidden as $needle) {
                $this->assertStringNotContainsString(
                    $needle,
                    $contents,
                    "Unexpected [{$needle}] in {$path}",
                );
            }
        }

        $this->addToAssertionCount(1);
    }

    /**
     * @return array<string, string>
     */
    private function phpFiles(string $directory): array
    {
        $this->assertDirectoryExists($directory);

        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
            }
        }

        return $files;
    }
}
