<?php

namespace Tests\Unit\Modules\Notifications;

use App\Modules\Notifications\Data\AuthenticationEmailMessage;
use App\Modules\Notifications\Data\AuthenticationEmailType;
use App\Modules\Notifications\Jobs\SendAuthenticationEmail;
use App\Modules\Notifications\Mail\AuthenticationMail;
use App\Modules\Notifications\Mail\PasswordResetEmail;
use App\Modules\Notifications\Mail\VerificationEmail;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthenticationMailTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://app.example.test']);
    }

    public function test_the_verification_mail_uses_the_expected_subject_and_views(): void
    {
        $mail = new VerificationEmail($this->url(), $this->expiresAt());

        $envelope = $mail->envelope();
        $content = $mail->content();

        $this->assertSame('Verify your email address', $envelope->subject);
        $this->assertSame('notifications::mail.verification', $content->view);
        $this->assertSame('notifications::mail.text.verification', $content->text);
    }

    public function test_the_password_reset_mail_uses_the_expected_subject_and_views(): void
    {
        $mail = new PasswordResetEmail($this->url(), $this->expiresAt());

        $envelope = $mail->envelope();
        $content = $mail->content();

        $this->assertSame('Reset your password', $envelope->subject);
        $this->assertSame('notifications::mail.password-reset', $content->view);
        $this->assertSame('notifications::mail.text.password-reset', $content->text);
    }

    public function test_the_from_address_comes_from_configuration(): void
    {
        config([
            'mail.from.address' => 'no-reply@sanad.test',
            'mail.from.name' => 'SANAD Test',
        ]);

        $envelope = (new VerificationEmail($this->url(), $this->expiresAt()))->envelope();

        $this->assertSame('no-reply@sanad.test', $envelope->from->address);
        $this->assertSame('SANAD Test', $envelope->from->name);
    }

    public function test_the_shared_view_data_contains_only_the_url_and_expiry(): void
    {
        $content = (new VerificationEmail($this->url(), $this->expiresAt()))->content();

        $this->assertSame(
            ['actionUrl', 'expiresAt', 'expiryStatement'],
            array_keys($content->with),
        );
        $this->assertSame($this->url(), $content->with['actionUrl']);
        $this->assertSame('2026-11-15 12:00 UTC', $content->with['expiresAt']);
        $this->assertSame('This link expires on 2026-11-15 12:00 UTC.', $content->with['expiryStatement']);
    }

    public function test_mailables_do_not_implement_should_queue(): void
    {
        $this->assertNotInstanceOf(ShouldQueue::class, new VerificationEmail($this->url(), $this->expiresAt()));
        $this->assertNotInstanceOf(ShouldQueue::class, new PasswordResetEmail($this->url(), $this->expiresAt()));
    }

    public function test_the_base_mailable_is_abstract(): void
    {
        $this->assertTrue((new \ReflectionClass(AuthenticationMail::class))->isAbstract());
    }

    public function test_the_job_maps_each_type_to_the_matching_mailable(): void
    {
        $job = new SendAuthenticationEmail(
            new AuthenticationEmailMessage(
                type: AuthenticationEmailType::Verification,
                recipient: 'person@example.test',
                actionUrl: $this->url(),
                expiresAt: $this->expiresAt(),
                correlationId: (string) Str::uuid7(),
            ),
        );

        $method = new \ReflectionMethod($job, 'mailable');
        $method->setAccessible(true);

        $this->assertInstanceOf(VerificationEmail::class, $method->invoke($job));
    }

    private function url(): string
    {
        return 'https://app.example.test/reset-password?token=abc123';
    }

    private function expiresAt(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-11-15 12:00:00', new DateTimeZone('UTC'));
    }
}
