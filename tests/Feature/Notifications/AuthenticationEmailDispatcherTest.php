<?php

namespace Tests\Feature\Notifications;

use App\Modules\Identity\Models\PendingRegistration;
use App\Modules\Notifications\Contracts\AuthenticationEmailDispatcher;
use App\Modules\Notifications\Data\AuthenticationEmailMessage;
use App\Modules\Notifications\Data\AuthenticationEmailType;
use App\Modules\Notifications\Jobs\SendAuthenticationEmail;
use App\Support\Observability\CorrelationContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\Concerns\InteractsWithOperationsLog;
use Tests\TestCase;

class AuthenticationEmailDispatcherTest extends TestCase
{
    use InteractsWithOperationsLog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://app.example.test']);

        $this->useTemporaryOperationsLog();
    }

    protected function tearDown(): void
    {
        $this->deleteOperationsLog();

        parent::tearDown();
    }

    public function test_a_valid_message_pushes_exactly_one_job(): void
    {
        Queue::fake();

        $message = $this->message();

        $this->dispatcher()->send($message);

        Queue::assertPushed(SendAuthenticationEmail::class, 1);
        Queue::assertPushed(SendAuthenticationEmail::class, function (SendAuthenticationEmail $job) use ($message): bool {
            return $job->message === $message;
        });
    }

    public function test_repeated_technical_delivery_attempts_do_not_increment_user_resend_count(): void
    {
        Mail::fake();
        $pending = PendingRegistration::query()->create([
            'email' => 'person@example.test',
            'registration_expires_at' => now()->addHours(24),
            'resend_count' => 0,
            'last_sent_at' => now(),
        ]);
        $message = new AuthenticationEmailMessage(
            AuthenticationEmailType::Verification,
            'person@example.test',
            'https://app.example.test/verify-email/test-token',
            new DateTimeImmutable('+1 hour', new DateTimeZone('UTC')),
            (string) Str::uuid7(),
        );
        $job = new SendAuthenticationEmail($message);

        $job->handle(app(CorrelationContext::class));
        $job->handle(app(CorrelationContext::class));

        $this->assertSame(0, $pending->fresh()->resend_count);
    }

    public function test_the_queued_job_keeps_the_original_url_and_expiry(): void
    {
        Queue::fake();
        $this->travelTo(new DateTimeImmutable('2026-11-15 11:00:00', new DateTimeZone('UTC')));

        $message = $this->message([
            'expiresAt' => new DateTimeImmutable('2026-11-15 12:00:00', new DateTimeZone('UTC')),
        ]);

        $this->dispatcher()->send($message);

        Queue::assertPushed(SendAuthenticationEmail::class, function (SendAuthenticationEmail $job): bool {
            return $job->message->actionUrl === 'https://app.example.test/reset-password?token=abc123'
                && $job->message->expiresAt->format('c') === '2026-11-15T12:00:00+00:00';
        });
    }

    public function test_an_expired_message_pushes_no_job_and_logs_without_personal_data(): void
    {
        Queue::fake();

        $message = $this->message([
            'expiresAt' => new DateTimeImmutable('now -1 minute', new DateTimeZone('UTC')),
        ]);

        $this->dispatcher()->send($message);

        Queue::assertNothingPushed();

        $log = $this->operationsLogContents();

        $this->assertStringContainsString('notification.email.expired', $log);
        $this->assertStringContainsString($message->correlationId, $log);
        $this->assertStringContainsString('password_reset', $log);
        $this->assertStringNotContainsString('person@example.test', $log);
        $this->assertStringNotContainsString('abc123', $log);
        $this->assertStringNotContainsString('reset-password', $log);
    }

    public function test_a_dispatch_failure_propagates_to_the_caller(): void
    {
        $this->app->instance(
            QueueFactory::class,
            Mockery::mock(QueueFactory::class, function (Mockery\MockInterface $mock): void {
                $mock->shouldReceive('connection')->once()->andThrow(new RuntimeException('queue unavailable'));
            }),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('queue unavailable');

        $this->dispatcher()->send($this->message());
    }

    public function test_a_dispatch_failure_does_not_write_an_audit_record(): void
    {
        $this->app->instance(
            QueueFactory::class,
            Mockery::mock(QueueFactory::class, function (Mockery\MockInterface $mock): void {
                $mock->shouldReceive('connection')->once()->andThrow(new RuntimeException('queue unavailable'));
            }),
        );

        try {
            $this->dispatcher()->send($this->message());
            $this->fail('Expected the dispatch failure to propagate.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_no_expiry_log_is_written_for_a_valid_message(): void
    {
        Queue::fake();

        $this->dispatcher()->send($this->message());

        $this->assertStringNotContainsString('notification.email.expired', $this->operationsLogContents());
    }

    public function test_the_contract_is_the_documented_entry_point(): void
    {
        $this->assertSame(
            ['send'],
            get_class_methods(AuthenticationEmailDispatcher::class),
        );
    }

    private function dispatcher(): AuthenticationEmailDispatcher
    {
        return app(AuthenticationEmailDispatcher::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function message(array $overrides = []): AuthenticationEmailMessage
    {
        $values = array_merge([
            'type' => AuthenticationEmailType::PasswordReset,
            'recipient' => 'person@example.test',
            'actionUrl' => 'https://app.example.test/reset-password?token=abc123',
            'expiresAt' => new DateTimeImmutable('+1 hour', new DateTimeZone('UTC')),
            'correlationId' => (string) Str::uuid7(),
        ], $overrides);

        return new AuthenticationEmailMessage(
            type: $values['type'],
            recipient: $values['recipient'],
            actionUrl: $values['actionUrl'],
            expiresAt: $values['expiresAt'],
            correlationId: $values['correlationId'],
        );
    }
}
