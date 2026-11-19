<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Identity\Models\PendingRegistration;
use App\Modules\Notifications\Contracts\AuthenticationEmailDispatcher;
use App\Modules\Notifications\Jobs\SendAuthenticationEmail;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Mockery;
use RuntimeException;
use Tests\Concerns\InteractsWithOperationsLog;
use Tests\TestCase;

class RegistrationNotificationIntegrationTest extends TestCase
{
    use DatabaseMigrations;
    use InteractsWithOperationsLog;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['app.url' => 'https://app.example.test']);
        URL::forceRootUrl('https://app.example.test');
        URL::forceScheme('https');
        $this->useTemporaryOperationsLog();
    }

    protected function tearDown(): void
    {
        PendingRegistration::query()->delete();
        User::query()->delete();
        $this->deleteOperationsLog();

        parent::tearDown();
    }

    public function test_eligible_registration_queues_a_verification_message_for_the_correct_recipient_and_route(): void
    {
        $this->travelTo(Carbon::parse('2026-11-17 12:00:00', 'UTC'));
        Queue::fake();

        $this->post(route('identity.register.store'), ['email' => 'eligible@example.test'])
            ->assertRedirect(route('identity.verification.notice'))
            ->assertSessionHas('status', 'If the address can be registered, instructions will be sent shortly.');

        $pending = PendingRegistration::query()->where('email', 'eligible@example.test')->firstOrFail();
        $this->assertSame(0, $pending->resend_count);
        $this->assertDatabaseMissing('users', ['email' => 'eligible@example.test']);

        Queue::assertPushed(SendAuthenticationEmail::class, 1);
        $job = Queue::pushed(SendAuthenticationEmail::class)->first();
        $this->assertNotNull($job);
        $this->assertSame('eligible@example.test', $job->message->recipient);
        $this->assertSame('verification', $job->message->template());

        $parts = parse_url($job->message->actionUrl);
        $token = basename((string) ($parts['path'] ?? ''));
        $this->assertSame('https', $parts['scheme'] ?? null);
        $this->assertSame('app.example.test', $parts['host'] ?? null);
        $this->assertSame('/verify-email/'.$token, $parts['path'] ?? null);
        $this->assertSame(hash('sha256', $token), $pending->token_hash);
        $this->assertSame(
            $pending->token_expires_at->toDateTimeImmutable()->format('c'),
            $job->message->expiresAt->format('c'),
        );
        $this->assertSame('2026-11-17T12:10:00+00:00', $job->message->expiresAt->format('c'));
        $this->assertNotNull(app('router')->getRoutes()->getByName('identity.verification.show'));
    }

    public function test_existing_account_keeps_the_generic_response_and_dispatches_no_message(): void
    {
        $existing = User::factory()->create(['email' => 'existing@example.test']);
        Queue::fake();

        $this->post(route('identity.register.store'), ['email' => $existing->email])
            ->assertRedirect(route('identity.verification.notice'))
            ->assertSessionHas('status', 'If the address can be registered, instructions will be sent shortly.');

        Queue::assertNothingPushed();
        $this->assertDatabaseMissing('pending_registrations', ['email' => $existing->email]);
    }

    public function test_notification_dispatch_failure_is_logged_without_sensitive_details_and_keeps_generic_response(): void
    {
        $dispatcher = Mockery::mock(AuthenticationEmailDispatcher::class);
        $dispatcher->shouldReceive('send')->once()->andThrow(new RuntimeException(
            'SMTP login failed for eligible@example.test with password=fake-password token=fake-verification-token',
        ));
        $this->app->instance(AuthenticationEmailDispatcher::class, $dispatcher);

        $this->post(route('identity.register.store'), ['email' => 'eligible@example.test'])
            ->assertRedirect(route('identity.verification.notice'))
            ->assertSessionHas('status', 'If the address can be registered, instructions will be sent shortly.');

        $this->assertDatabaseHas('pending_registrations', [
            'email' => 'eligible@example.test',
            'resend_count' => 0,
        ]);

        $log = $this->operationsLogContents();
        $this->assertStringContainsString('identity.registration_email_queue_failed', $log);
        $this->assertStringContainsString(RuntimeException::class, $log);
        $this->assertStringNotContainsString('eligible@example.test', $log);
        $this->assertStringNotContainsString('fake-password', $log);
        $this->assertStringNotContainsString('fake-verification-token', $log);
        $this->assertStringNotContainsString('SMTP login failed', $log);
    }
}
