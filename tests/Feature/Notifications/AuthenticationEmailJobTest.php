<?php

namespace Tests\Feature\Notifications;

use App\Modules\Notifications\Data\AuthenticationEmailMessage;
use App\Modules\Notifications\Data\AuthenticationEmailType;
use App\Modules\Notifications\Exceptions\AuthenticationEmailDeliveryException;
use App\Modules\Notifications\Jobs\SendAuthenticationEmail;
use App\Modules\Notifications\Mail\VerificationEmail;
use App\Support\Observability\CorrelationContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\Concerns\InteractsWithOperationsLog;
use Tests\TestCase;

class AuthenticationEmailJobTest extends TestCase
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

    public function test_the_job_implements_the_required_interfaces(): void
    {
        $job = $this->job();

        $this->assertInstanceOf(ShouldQueue::class, $job);
        $this->assertInstanceOf(ShouldQueueAfterCommit::class, $job);
        $this->assertInstanceOf(ShouldBeEncrypted::class, $job);
    }

    public function test_the_job_properties_match_the_approved_retry_policy(): void
    {
        $job = $this->job();

        $this->assertSame(4, $job->tries);
        $this->assertSame([30, 120, 300], $job->backoff);
        $this->assertSame(30, $job->timeout);
    }

    public function test_a_valid_message_is_sent_synchronously_through_the_mailable(): void
    {
        Mail::fake();

        $this->job()->handle(app(CorrelationContext::class));

        Mail::assertSent(VerificationEmail::class, function (VerificationEmail $mail): bool {
            $content = $mail->content();

            return $content->view === 'notifications::mail.verification'
                && $content->with['actionUrl'] === $this->url();
        });
    }

    public function test_the_correlation_context_is_restored_while_sending_and_cleared_afterwards(): void
    {
        $job = $this->job();
        $context = app(CorrelationContext::class);

        Mail::fake();
        Mail::assertNothingSent();

        Mail::shouldReceive('to')->once()->andReturnUsing(function (string $recipient) use ($context, $job): PendingMail {
            $this->assertSame($job->message->correlationId, $context->current());
            $this->assertSame('person@example.test', $recipient);

            return Mockery::mock(PendingMail::class)
                ->shouldReceive('sendNow')->once()->andReturnNull()
                ->getMock();
        });

        $job->handle($context);

        $this->assertNull($context->current());
    }

    public function test_an_expired_message_is_not_rendered_or_sent(): void
    {
        Mail::fake();

        $job = $this->job([
            'expiresAt' => new DateTimeImmutable('now -1 minute', new DateTimeZone('UTC')),
        ]);

        $job->handle(app(CorrelationContext::class));

        Mail::assertNothingSent();

        $log = $this->operationsLogContents();

        $this->assertStringContainsString('notification.email.expired', $log);
        $this->assertStringContainsString($job->message->correlationId, $log);
        $this->assertStringContainsString('verification', $log);
        $this->assertStringNotContainsString('person@example.test', $log);
        $this->assertStringNotContainsString('token=abc123', $log);
    }

    public function test_a_transport_failure_is_replaced_with_a_fixed_data_free_exception(): void
    {
        $job = $this->job();

        $pending = Mockery::mock(PendingMail::class);
        $pending->shouldReceive('sendNow')->once()->andThrow(
            new RuntimeException('SMTP error: RCPT TO:<person@example.test> token=abc123 https://app.example.test/verify-email?token=abc123')
        );

        Mail::shouldReceive('to')->once()->andReturn($pending);

        try {
            $job->handle(app(CorrelationContext::class));
            $this->fail('Expected a delivery exception.');
        } catch (AuthenticationEmailDeliveryException $exception) {
            $this->assertSame('Authentication email delivery failed.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('person@example.test', $exception->getMessage());
            $this->assertStringNotContainsString('abc123', $exception->getMessage());
        }

        $log = $this->operationsLogContents();

        $this->assertStringContainsString('notification.email.failed_attempt', $log);
        $this->assertStringContainsString(RuntimeException::class, $log);
        $this->assertStringContainsString('exception_class', $log);
        $this->assertStringContainsString('error_code', $log);
        $this->assertStringNotContainsString('person@example.test', $log);
        $this->assertStringNotContainsString('token=abc123', $log);
        $this->assertStringNotContainsString('RCPT TO', $log);
    }

    public function test_the_failed_hook_logs_sanitized_context_only(): void
    {
        $job = $this->job();

        $job->failed(new AuthenticationEmailDeliveryException);

        $log = $this->operationsLogContents();

        $this->assertStringContainsString('notification.email.failed', $log);
        $this->assertStringContainsString($job->message->correlationId, $log);
        $this->assertStringContainsString('template', $log);
        $this->assertStringContainsString('delivery_attempt', $log);
        $this->assertStringNotContainsString('person@example.test', $log);
        $this->assertStringNotContainsString('token=abc123', $log);
        $this->assertStringNotContainsString('app.example.test', $log);
    }

    public function test_the_job_never_writes_an_audit_record(): void
    {
        $pending = Mockery::mock(PendingMail::class);
        $pending->shouldReceive('sendNow')->once()->andThrow(new RuntimeException('transport failure'));

        Mail::shouldReceive('to')->once()->andReturn($pending);

        try {
            $this->job()->handle(app(CorrelationContext::class));
        } catch (AuthenticationEmailDeliveryException) {
            // Expected.
        }

        $this->assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_serialization_reuses_the_same_url_token_and_expiry(): void
    {
        $job = $this->job();

        $restored = unserialize(serialize($job));

        $this->assertInstanceOf(SendAuthenticationEmail::class, $restored);
        $this->assertSame($job->message->actionUrl, $restored->message->actionUrl);
        $this->assertSame($job->message->expiresAt->format('c'), $restored->message->expiresAt->format('c'));
        $this->assertSame($job->message->recipient, $restored->message->recipient);
        $this->assertSame($job->message->type, $restored->message->type);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function job(array $overrides = []): SendAuthenticationEmail
    {
        $values = array_merge([
            'type' => AuthenticationEmailType::Verification,
            'recipient' => 'person@example.test',
            'actionUrl' => $this->url(),
            'expiresAt' => new DateTimeImmutable('+1 hour', new DateTimeZone('UTC')),
            'correlationId' => (string) Str::uuid7(),
        ], $overrides);

        return new SendAuthenticationEmail(new AuthenticationEmailMessage(
            type: $values['type'],
            recipient: $values['recipient'],
            actionUrl: $values['actionUrl'],
            expiresAt: $values['expiresAt'],
            correlationId: $values['correlationId'],
        ));
    }

    private function url(): string
    {
        return 'https://app.example.test/verify-email?token=abc123';
    }
}
