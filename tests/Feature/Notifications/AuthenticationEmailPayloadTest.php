<?php

namespace Tests\Feature\Notifications;

use App\Modules\Notifications\Data\AuthenticationEmailMessage;
use App\Modules\Notifications\Data\AuthenticationEmailType;
use App\Modules\Notifications\Jobs\SendAuthenticationEmail;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthenticationEmailPayloadTest extends TestCase
{
    use DatabaseMigrations;

    private const RECIPIENT = 'person@example.test';

    private const TOKEN = 'payload-secret-token-abc123';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://app.example.test',
            'queue.default' => 'database',
        ]);
    }

    public function test_the_database_queue_receives_one_job_for_the_message(): void
    {
        $message = $this->message();

        SendAuthenticationEmail::dispatch($message);

        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_the_raw_payload_carries_the_approved_retry_policy(): void
    {
        $payload = $this->dispatchAndDecodePayload();

        $this->assertSame(4, $payload['maxTries']);
        $this->assertSame('30,120,300', $payload['backoff']);
        $this->assertSame(30, $payload['timeout']);
        $this->assertNull($payload['retryUntil']);
        $this->assertSame(SendAuthenticationEmail::class, $payload['data']['commandName']);
    }

    public function test_the_worker_retry_after_exceeds_the_job_timeout(): void
    {
        $this->assertGreaterThan(
            (new SendAuthenticationEmail($this->message()))->timeout,
            (int) config('queue.connections.database.retry_after'),
        );
    }

    public function test_the_serialized_command_is_encrypted_in_the_raw_payload(): void
    {
        $payload = $this->dispatchAndDecodePayload();

        $command = $payload['data']['command'];

        $this->assertIsString($command);

        // A plain serialized object starts with "O:"; the stored value is a
        // Laravel encrypted envelope instead.
        $this->assertStringStartsWith('eyJ', $command);
        $this->assertStringNotContainsString('SendAuthenticationEmail', $command);
        $this->assertStringNotContainsString(self::RECIPIENT, $command);
        $this->assertStringNotContainsString(self::TOKEN, $command);
    }

    public function test_the_raw_payload_contains_no_recipient_url_or_token(): void
    {
        $row = $this->dispatchRow();

        $this->assertStringNotContainsString(self::RECIPIENT, (string) $row->payload);
        $this->assertStringNotContainsString(self::TOKEN, (string) $row->payload);
        $this->assertStringNotContainsString('reset-password', (string) $row->payload);
    }

    public function test_the_encrypted_command_decrypts_to_the_original_message(): void
    {
        $payload = $this->dispatchAndDecodePayload();

        $serialized = Crypt::decrypt($payload['data']['command']);
        $restored = unserialize($serialized);

        $this->assertInstanceOf(SendAuthenticationEmail::class, $restored);
        $this->assertSame(self::RECIPIENT, $restored->message->recipient);
        $this->assertSame($this->url(), $restored->message->actionUrl);
        $this->assertSame(AuthenticationEmailType::PasswordReset, $restored->message->type);
        $this->assertSame(4, $restored->tries);
        $this->assertSame([30, 120, 300], $restored->backoff);
        $this->assertSame(30, $restored->timeout);
    }

    public function test_the_payload_carries_no_delivery_table_reference(): void
    {
        $payload = $this->dispatchAndDecodePayload();
        $encoded = json_encode($payload);

        $this->assertStringNotContainsString('notification_deliveries', (string) $encoded);
        $this->assertStringNotContainsString('Notifiable', (string) $encoded);
    }

    private function dispatchRow(): object
    {
        SendAuthenticationEmail::dispatch($this->message());

        $row = DB::table('jobs')->first();

        $this->assertNotNull($row, 'The database queue did not receive the job.');

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function dispatchAndDecodePayload(): array
    {
        $row = $this->dispatchRow();

        $payload = json_decode((string) $row->payload, true);

        $this->assertIsArray($payload);

        return $payload;
    }

    private function message(): AuthenticationEmailMessage
    {
        return new AuthenticationEmailMessage(
            type: AuthenticationEmailType::PasswordReset,
            recipient: self::RECIPIENT,
            actionUrl: $this->url(),
            expiresAt: new DateTimeImmutable('+30 minutes', new DateTimeZone('UTC')),
            correlationId: (string) Str::uuid7(),
        );
    }

    private function url(): string
    {
        return 'https://app.example.test/reset-password?token='.self::TOKEN;
    }
}
