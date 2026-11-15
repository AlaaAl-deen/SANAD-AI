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

    public function test_neither_module_depends_on_identity_or_user_management(): void
    {
        foreach (['Modules/Notifications', 'Modules/Audit'] as $path) {
            $this->assertModuleDoesNotContain($path, [
                'App\Modules\Identity',
                'App\Modules\UserManagement',
                'App\Modules\AccessControl',
            ]);
        }
    }

    public function test_identity_uses_public_contracts_and_future_modules_remain_absent(): void
    {
        $this->assertDirectoryExists(app_path('Modules/Identity'));
        $this->assertDirectoryDoesNotExist(app_path('Modules/UserManagement'));
        $this->assertDirectoryDoesNotExist(app_path('Modules/AccessControl'));
        $this->assertModuleDoesNotContain('Modules/Identity', [
            'HmacAttemptedIdentityHasher',
            'DatabaseAuditRecorder',
            'FailOpenAuditRecorder',
            'AuditLog',
            'QueuedAuthenticationEmailDispatcher',
            'App\\Modules\\UserManagement',
            'App\\Modules\\AccessControl',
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

    public function test_no_audit_or_notification_route_is_registered(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->map(fn ($route): string => strtolower($route->uri()))
            ->filter(fn (string $uri): bool => str_contains($uri, 'audit')
                || str_contains($uri, 'notification')
                || str_contains($uri, 'failed'));

        $this->assertCount(0, $routes);
    }

    public function test_no_notification_or_delivery_table_exists(): void
    {
        $this->assertFalse(Schema::hasTable('notifications'));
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
