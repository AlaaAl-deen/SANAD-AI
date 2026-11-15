<?php

namespace Tests\Feature\Notifications;

use App\Modules\Notifications\Contracts\AuthenticationEmailDispatcher;
use App\Modules\Notifications\Data\AuthenticationEmailMessage;
use App\Modules\Notifications\Data\AuthenticationEmailType;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Proves ShouldQueueAfterCommit against the real database queue.
 *
 * These tests use DatabaseMigrations, not RefreshDatabase: the per-test
 * transaction installed by RefreshDatabase never commits, so after-commit
 * callbacks are discarded and the assertion would be meaningless.
 */
class AuthenticationEmailAfterCommitTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://app.example.test',
            'queue.default' => 'database',
        ]);
    }

    public function test_no_job_is_queued_before_the_active_transaction_commits(): void
    {
        DB::transaction(function (): void {
            $this->dispatcher()->send($this->message());

            $this->assertSame(0, DB::table('jobs')->count(), 'The job was queued before commit.');
        });

        $this->assertSame(1, DB::table('jobs')->count(), 'The job was not queued after commit.');
    }

    public function test_a_rolled_back_transaction_queues_no_job(): void
    {
        DB::beginTransaction();

        $this->dispatcher()->send($this->message());

        $this->assertSame(0, DB::table('jobs')->count());

        DB::rollBack();

        $this->assertSame(0, DB::table('jobs')->count(), 'A rolled-back dispatch must not queue a job.');
    }

    public function test_a_dispatch_outside_a_transaction_queues_immediately(): void
    {
        $this->dispatcher()->send($this->message());

        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_a_message_is_queued_once_per_dispatch(): void
    {
        DB::transaction(function (): void {
            $this->dispatcher()->send($this->message());
        });

        DB::transaction(function (): void {
            $this->dispatcher()->send($this->message());
        });

        $this->assertSame(2, DB::table('jobs')->count());
    }

    private function dispatcher(): AuthenticationEmailDispatcher
    {
        return app(AuthenticationEmailDispatcher::class);
    }

    private function message(): AuthenticationEmailMessage
    {
        return new AuthenticationEmailMessage(
            type: AuthenticationEmailType::Verification,
            recipient: 'person@example.test',
            actionUrl: 'https://app.example.test/verify-email?token=abc123',
            expiresAt: new DateTimeImmutable('+1 hour', new DateTimeZone('UTC')),
            correlationId: (string) Str::uuid7(),
        );
    }
}
