<?php

namespace Tests\Unit\Modules\Notifications;

use App\Modules\Notifications\Data\AuthenticationEmailMessage;
use App\Modules\Notifications\Data\AuthenticationEmailType;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

class AuthenticationEmailMessageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'http://localhost']);
    }

    public function test_the_enum_contains_only_the_two_approved_types(): void
    {
        $this->assertSame(
            ['verification', 'password_reset'],
            array_map(static fn (AuthenticationEmailType $type): string => $type->value, AuthenticationEmailType::cases()),
        );
    }

    public function test_a_valid_verification_message_exposes_its_values(): void
    {
        $expiresAt = new DateTimeImmutable('2026-11-15 12:00:00', new DateTimeZone('UTC'));
        $correlationId = $this->correlationId();

        $message = new AuthenticationEmailMessage(
            type: AuthenticationEmailType::Verification,
            recipient: 'person@example.test',
            actionUrl: $this->trustedUrl(),
            expiresAt: $expiresAt,
            correlationId: $correlationId,
        );

        $this->assertSame(AuthenticationEmailType::Verification, $message->type);
        $this->assertSame('verification', $message->template());
        $this->assertSame('person@example.test', $message->recipient);
        $this->assertSame($this->trustedUrl(), $message->actionUrl);
        $this->assertSame($expiresAt, $message->expiresAt);
        $this->assertSame($correlationId, $message->correlationId);
    }

    public function test_a_valid_password_reset_message_is_accepted(): void
    {
        $message = $this->message([
            'type' => AuthenticationEmailType::PasswordReset,
        ]);

        $this->assertSame(AuthenticationEmailType::PasswordReset, $message->type);
        $this->assertSame('password_reset', $message->template());
    }

    public function test_an_invalid_recipient_is_rejected(): void
    {
        foreach (['not-an-email', 'person@', '@example.test', 'person@example'] as $recipient) {
            $this->assertRejected(['recipient' => $recipient]);
        }
    }

    public function test_a_recipient_with_carriage_return_or_line_feed_is_rejected(): void
    {
        foreach (["person@example.test\r", "person@example.test\n", "person@example.test\r\nBcc: x@example.test"] as $recipient) {
            $this->assertRejected(['recipient' => $recipient]);
        }
    }

    public function test_an_invalid_correlation_id_is_rejected(): void
    {
        foreach (['', 'not-a-uuid'] as $correlationId) {
            $this->assertRejected(['correlationId' => $correlationId]);
        }
    }

    public function test_rejection_messages_never_include_the_recipient_or_url(): void
    {
        $recipient = 'sensitive-person@example.test';
        $url = 'https://evil.example.test/reset?token=super-secret-token';

        try {
            $this->message(['recipient' => $recipient, 'actionUrl' => $url]);
            $this->fail('Expected the message to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringNotContainsString($recipient, $exception->getMessage());
            $this->assertStringNotContainsString('evil.example.test', $exception->getMessage());
            $this->assertStringNotContainsString('super-secret-token', $exception->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function assertRejected(array $overrides): void
    {
        try {
            $this->message($overrides);
            $this->fail('Expected the message to be rejected.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function message(array $overrides = []): AuthenticationEmailMessage
    {
        $values = array_merge([
            'type' => AuthenticationEmailType::Verification,
            'recipient' => 'person@example.test',
            'actionUrl' => $this->trustedUrl(),
            'expiresAt' => new DateTimeImmutable('2026-11-15 12:00:00', new DateTimeZone('UTC')),
            'correlationId' => $this->correlationId(),
        ], $overrides);

        return new AuthenticationEmailMessage(
            type: $values['type'],
            recipient: $values['recipient'],
            actionUrl: $values['actionUrl'],
            expiresAt: $values['expiresAt'],
            correlationId: $values['correlationId'],
        );
    }

    private function trustedUrl(): string
    {
        return 'http://localhost/reset-password?token=abc123';
    }

    private function correlationId(): string
    {
        return (string) Str::uuid7();
    }
}
