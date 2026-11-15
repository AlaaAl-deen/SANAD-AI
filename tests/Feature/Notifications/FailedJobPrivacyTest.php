<?php

namespace Tests\Feature\Notifications;

use App\Modules\Notifications\Data\AuthenticationEmailMessage;
use App\Modules\Notifications\Data\AuthenticationEmailType;
use App\Modules\Notifications\Exceptions\AuthenticationEmailDeliveryException;
use App\Modules\Notifications\Jobs\SendAuthenticationEmail;
use App\Support\Observability\CorrelationContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\Concerns\InteractsWithOperationsLog;
use Tests\TestCase;

/**
 * Proves the failure boundary keeps transport data out of failed_jobs.
 *
 * The original SMTP-style exception contains the recipient, the token, and
 * the action URL. The job replaces it with a fixed-message exception before
 * the framework ever records the failure.
 */
class FailedJobPrivacyTest extends TestCase
{
    use DatabaseMigrations;
    use InteractsWithOperationsLog;

    private const RECIPIENT = 'person@example.test';

    private const TOKEN = 'failed-job-secret-token-abc123';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://app.example.test',
            'queue.default' => 'database',
        ]);

        $this->useTemporaryOperationsLog();
    }

    protected function tearDown(): void
    {
        $this->deleteOperationsLog();

        parent::tearDown();
    }

    public function test_a_forced_transport_failure_records_no_sensitive_data_in_failed_jobs(): void
    {
        $job = $this->dispatchJob();
        $payload = (string) DB::table('jobs')->value('payload');

        $transportMessage = $this->forceTransportFailure();

        try {
            $job->handle(app(CorrelationContext::class));
            $this->fail('Expected the delivery failure to be raised.');
        } catch (AuthenticationEmailDeliveryException $exception) {
            $this->assertSame('Authentication email delivery failed.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }

        $failed = $this->recordFailure($payload, new AuthenticationEmailDeliveryException);
        $exceptionColumn = (string) $failed->exception;
        $payloadColumn = (string) $failed->payload;

        $this->assertStringContainsString('Authentication email delivery failed.', $exceptionColumn);

        foreach ([$exceptionColumn, $payloadColumn] as $recorded) {
            $this->assertStringNotContainsString(self::RECIPIENT, $recorded);
            $this->assertStringNotContainsString(self::TOKEN, $recorded);
            $this->assertStringNotContainsString('RCPT TO', $recorded);
            $this->assertStringNotContainsString('smtp.internal.example.test', $recorded);
            $this->assertStringNotContainsString('reset-password', $recorded);
        }

        // The fixture really did carry the sensitive values; the boundary removed them.
        $this->assertStringContainsString(self::RECIPIENT, $transportMessage);
        $this->assertStringContainsString(self::TOKEN, $transportMessage);
    }

    public function test_the_failed_job_payload_is_still_encrypted(): void
    {
        $job = $this->dispatchJob();
        $payload = (string) DB::table('jobs')->value('payload');

        $this->forceTransportFailure();

        try {
            $job->handle(app(CorrelationContext::class));
        } catch (AuthenticationEmailDeliveryException) {
            // Expected.
        }

        $failed = $this->recordFailure($payload, new AuthenticationEmailDeliveryException);
        $decoded = json_decode((string) $failed->payload, true);

        $this->assertStringStartsWith('eyJ', (string) $decoded['data']['command']);
        $this->assertStringNotContainsString('SendAuthenticationEmail', (string) $decoded['data']['command']);
    }

    public function test_the_final_failure_log_contains_only_allowlisted_context(): void
    {
        $job = $this->dispatchJob();

        $this->forceTransportFailure();

        try {
            $job->handle(app(CorrelationContext::class));
        } catch (AuthenticationEmailDeliveryException $exception) {
            $job->failed($exception);
        }

        $log = $this->operationsLogContents();

        $this->assertStringContainsString('notification.email.failed_attempt', $log);
        $this->assertStringContainsString('notification.email.failed', $log);
        $this->assertStringContainsString($job->message->correlationId, $log);
        $this->assertStringContainsString('exception_class', $log);

        foreach ([self::RECIPIENT, self::TOKEN, 'RCPT TO', 'smtp.internal.example.test', 'reset-password'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $log);
        }
    }

    public function test_failed_jobs_are_never_exposed_through_a_route(): void
    {
        $routes = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route): bool => str_contains(strtolower($route->uri()), 'failed'));

        $this->assertCount(0, $routes);
    }

    private function dispatchJob(): SendAuthenticationEmail
    {
        $message = new AuthenticationEmailMessage(
            type: AuthenticationEmailType::PasswordReset,
            recipient: self::RECIPIENT,
            actionUrl: 'https://app.example.test/reset-password?token='.self::TOKEN,
            expiresAt: new DateTimeImmutable('+1 hour', new DateTimeZone('UTC')),
            correlationId: (string) Str::uuid7(),
        );

        $job = new SendAuthenticationEmail($message);

        SendAuthenticationEmail::dispatch($message);

        return $job;
    }

    private function forceTransportFailure(): string
    {
        $transportMessage = sprintf(
            'SMTP error 550: RCPT TO:<%s> rejected by smtp.internal.example.test; action=https://app.example.test/reset-password?token=%s',
            self::RECIPIENT,
            self::TOKEN,
        );

        $pending = Mockery::mock(PendingMail::class);
        $pending->shouldReceive('sendNow')->once()->andThrow(new RuntimeException($transportMessage));

        Mail::shouldReceive('to')->once()->andReturn($pending);

        return $transportMessage;
    }

    private function recordFailure(string $payload, \Throwable $exception): object
    {
        $this->assertNotSame('', $payload);

        // Confirm the payload is the encrypted one produced by the real queue.
        $decoded = json_decode($payload, true);
        $this->assertStringStartsWith('eyJ', (string) $decoded['data']['command']);

        app('queue.failer')->log('database', 'default', $payload, $exception);

        $failed = DB::table('failed_jobs')->first();

        $this->assertNotNull($failed, 'The failure was not recorded.');

        return $failed;
    }
}
