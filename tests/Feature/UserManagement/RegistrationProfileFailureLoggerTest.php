<?php

namespace Tests\Feature\UserManagement;

use App\Modules\UserManagement\Infrastructure\Logging\RegistrationProfileFailureLogger;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class RegistrationProfileFailureLoggerTest extends TestCase
{
    public function test_operations_logger_failure_uses_safe_structured_fallback_without_exception_message(): void
    {
        $fallbackRecord = null;
        $logger = new RegistrationProfileFailureLogger(static function (string $line) use (&$fallbackRecord): void {
            $fallbackRecord = $line;
        });
        Log::shouldReceive('channel')->once()->with('operations')->andThrow(new RuntimeException('logger failure detail'));

        $logger->error(
            eventName: 'usermanagement.personal_profile_registration_provisioning_failed',
            source: 'identity.registration',
            userId: 42,
            occurredAt: new DateTimeImmutable('2026-11-16T09:00:00Z'),
            exception: new RuntimeException('sensitive exception message'),
            failureCategory: 'profile_provisioning_failed',
        );

        $this->assertIsString($fallbackRecord);
        $this->assertStringContainsString('"level":"ERROR"', $fallbackRecord);
        $this->assertStringContainsString('"user_id":42', $fallbackRecord);
        $this->assertStringContainsString(RuntimeException::class, $fallbackRecord);
        $this->assertStringNotContainsString('logger failure detail', $fallbackRecord);
        $this->assertStringNotContainsString('sensitive exception message', $fallbackRecord);
        $this->assertStringNotContainsString('password', strtolower($fallbackRecord));
        $this->assertStringNotContainsString('token', strtolower($fallbackRecord));
    }

    public function test_fallback_writer_failure_is_contained(): void
    {
        $logger = new RegistrationProfileFailureLogger(static function (): never {
            throw new RuntimeException('fallback failure detail');
        });
        Log::shouldReceive('channel')->once()->with('operations')->andThrow(new RuntimeException('operations failure detail'));

        $logger->error(
            eventName: 'usermanagement.personal_profile_registration_provisioning_failed',
            source: 'identity.registration',
            userId: 42,
            occurredAt: null,
            exception: new RuntimeException('private profile error'),
            failureCategory: 'profile_provisioning_failed',
        );

        $this->assertTrue(true, 'Neither logging path may throw into the registration event consumer.');
    }
}
