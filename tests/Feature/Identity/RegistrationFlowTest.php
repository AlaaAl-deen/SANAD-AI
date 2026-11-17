<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Identity\Events\UserRegistrationCompleted;
use App\Modules\Identity\Models\PendingRegistration;
use App\Modules\Identity\Services\RegistrationService;
use App\Modules\Notifications\Contracts\AuthenticationEmailDispatcher;
use App\Modules\Notifications\Data\AuthenticationEmailMessage;
use App\Modules\UserManagement\Infrastructure\Logging\RegistrationProfileFailureLogger;
use App\Modules\UserManagement\Listeners\CreatePersonalProfileFromRegistration;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Mockery;
use Tests\TestCase;

class RegistrationFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_requires_explicit_confirmation_before_creating_a_user(): void
    {
        $this->withoutVite();
        $message = null;
        $dispatcher = Mockery::mock(AuthenticationEmailDispatcher::class);
        $dispatcher->shouldReceive('send')->once()->with(Mockery::on(function (AuthenticationEmailMessage $value) use (&$message): bool {
            $message = $value;

            return true;
        }));
        $this->app->instance(AuthenticationEmailDispatcher::class, $dispatcher);

        $this->post(route('identity.register.store'), ['email' => 'person@example.test'])
            ->assertRedirect(route('identity.verification.notice'));

        $pending = PendingRegistration::query()->firstOrFail();
        $this->assertSame(0, $pending->resend_count, 'The initial verification email is not counted as a resend.');
        $this->assertSame(64, strlen((string) $pending->token_hash));
        $this->assertDatabaseMissing('users', ['email' => 'person@example.test']);
        $this->assertInstanceOf(AuthenticationEmailMessage::class, $message);

        parse_str((string) parse_url($message->actionUrl, PHP_URL_QUERY), $query);
        $token = basename((string) parse_url($message->actionUrl, PHP_URL_PATH));
        $this->assertNotSame($token, $pending->token_hash);

        $this->get(route('identity.verification.show', ['token' => $token]))
            ->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Confirm your email');
        $this->assertNull($pending->fresh()->verified_at);

        $this->post(route('identity.verification.confirm', ['token' => $token]))
            ->assertRedirect(route('identity.registration.password.create'));
        $this->assertNotNull($pending->fresh()->verified_at);
        $this->assertDatabaseMissing('users', ['email' => 'person@example.test']);

        $this->post(route('identity.registration.password.store'), [
            'password' => 'correct horse battery staple',
            'password_confirmation' => 'correct horse battery staple',
        ])->assertRedirect(route('identity.home'));

        $this->assertAuthenticated();
        $user = User::query()->where('email', 'person@example.test')->firstOrFail();
        $this->assertNull($user->name);
        $this->assertSame('active', $user->status);
        $this->assertNotNull($user->email_verified_at);
        $this->assertDatabaseMissing('pending_registrations', ['email' => 'person@example.test']);
        $profile = PersonalProfile::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame('incomplete', $profile->profile_completion_status);
        $this->assertNull($profile->full_name);
    }

    public function test_opening_a_verification_link_does_not_consume_it(): void
    {
        $this->withoutVite();
        $token = 'known-test-token';
        $pending = PendingRegistration::query()->create([
            'email' => 'person@example.test',
            'token_hash' => hash('sha256', $token),
            'token_expires_at' => now()->addMinutes(10),
            'registration_expires_at' => now()->addHours(24),
            'resend_count' => 1,
            'last_sent_at' => now(),
        ]);

        $this->get(route('identity.verification.show', ['token' => $token]))->assertOk();
        $this->assertSame(hash('sha256', $token), $pending->fresh()->token_hash);
        $this->assertNull($pending->fresh()->verified_at);
    }

    public function test_confirmation_consumes_the_token_and_cannot_be_replayed(): void
    {
        $this->withoutVite();
        $token = 'single-use-test-token';
        PendingRegistration::query()->create([
            'email' => 'person@example.test',
            'token_hash' => hash('sha256', $token),
            'token_expires_at' => now()->addMinutes(10),
            'registration_expires_at' => now()->addHours(24),
            'resend_count' => 1,
            'last_sent_at' => now(),
        ]);

        $this->post(route('identity.verification.confirm', ['token' => $token]))
            ->assertRedirect(route('identity.registration.password.create'));
        $this->post(route('identity.verification.confirm', ['token' => $token]))
            ->assertRedirect(route('identity.register'));

        $this->assertDatabaseMissing('users', ['email' => 'person@example.test']);
        $this->assertNull(PendingRegistration::query()->firstOrFail()->token_hash);
    }

    public function test_expired_verification_token_is_rejected(): void
    {
        $this->withoutVite();
        $token = 'expired-test-token';
        PendingRegistration::query()->create([
            'email' => 'person@example.test',
            'token_hash' => hash('sha256', $token),
            'token_expires_at' => now()->subSecond(),
            'registration_expires_at' => now()->addHours(24),
            'resend_count' => 1,
            'last_sent_at' => now()->subMinutes(11),
        ]);

        $this->get(route('identity.verification.show', ['token' => $token]))
            ->assertRedirect(route('identity.register'));

        $this->assertDatabaseMissing('users', ['email' => 'person@example.test']);
    }

    public function test_existing_account_registration_uses_the_same_generic_response(): void
    {
        $existing = User::factory()->create(['email' => 'existing@example.test']);
        $dispatcher = Mockery::mock(AuthenticationEmailDispatcher::class);
        $dispatcher->shouldNotReceive('send');
        $this->app->instance(AuthenticationEmailDispatcher::class, $dispatcher);

        $this->post(route('identity.register.store'), ['email' => $existing->email])
            ->assertRedirect(route('identity.verification.notice'))
            ->assertSessionHas('status', 'If the address can be registered, instructions will be sent shortly.');

        $this->assertDatabaseMissing('pending_registrations', ['email' => $existing->email]);
    }

    public function test_profile_listener_failure_does_not_fail_committed_registration(): void
    {
        $pending = PendingRegistration::query()->create([
            'email' => 'listener-failure@example.test',
            'verified_at' => now('UTC'),
            'registration_expires_at' => now('UTC')->addDay(),
            'resend_count' => 0,
        ]);

        $listener = Mockery::mock(CreatePersonalProfileFromRegistration::class);
        $listener->shouldReceive('handle')->once()->andThrow(new \RuntimeException('private failure detail'));
        $this->app->instance(CreatePersonalProfileFromRegistration::class, $listener);

        $this->withSession(['identity.pending_registration_id' => $pending->id])
            ->post(route('identity.registration.password.store'), [
                'password' => 'correct horse battery staple',
                'password_confirmation' => 'correct horse battery staple',
            ])
            ->assertRedirect(route('identity.home'));

        $user = User::query()->where('email', 'listener-failure@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseMissing('personal_profiles', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('pending_registrations', ['email' => 'listener-failure@example.test']);
    }

    public function test_profile_listener_resolution_failure_does_not_fail_committed_registration(): void
    {
        $pending = PendingRegistration::query()->create([
            'email' => 'listener-resolution-failure@example.test',
            'verified_at' => now('UTC'),
            'registration_expires_at' => now('UTC')->addDay(),
            'resend_count' => 0,
        ]);

        $this->app->bind(CreatePersonalProfileFromRegistration::class, static function (): never {
            throw new \RuntimeException('private resolution detail');
        });

        $this->withSession(['identity.pending_registration_id' => $pending->id])
            ->post(route('identity.registration.password.store'), [
                'password' => 'correct horse battery staple',
                'password_confirmation' => 'correct horse battery staple',
            ])
            ->assertRedirect(route('identity.home'));

        $user = User::query()->where('email', 'listener-resolution-failure@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseMissing('personal_profiles', ['user_id' => $user->id]);
    }

    public function test_profile_logger_failure_does_not_fail_committed_registration(): void
    {
        $pending = PendingRegistration::query()->create([
            'email' => 'listener-logger-failure@example.test',
            'verified_at' => now('UTC'),
            'registration_expires_at' => now('UTC')->addDay(),
            'resend_count' => 0,
        ]);

        $listener = Mockery::mock(CreatePersonalProfileFromRegistration::class);
        $listener->shouldReceive('handle')->once()->andThrow(new \RuntimeException('private profile detail'));
        $this->app->instance(CreatePersonalProfileFromRegistration::class, $listener);
        $logger = Mockery::mock(RegistrationProfileFailureLogger::class);
        $logger->shouldReceive('error')->once()->andThrow(new \RuntimeException('private logger detail'));
        $this->app->instance(RegistrationProfileFailureLogger::class, $logger);

        $this->withSession(['identity.pending_registration_id' => $pending->id])
            ->post(route('identity.registration.password.store'), [
                'password' => 'correct horse battery staple',
                'password_confirmation' => 'correct horse battery staple',
            ])
            ->assertRedirect(route('identity.home'));

        $user = User::query()->where('email', 'listener-logger-failure@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseMissing('personal_profiles', ['user_id' => $user->id]);
    }

    public function test_invalid_or_existing_account_paths_do_not_publish_registration_completion(): void
    {
        Event::fake([UserRegistrationCompleted::class]);
        $registrations = app(RegistrationService::class);

        $this->assertNull($registrations->createUserFromPending(999999, 'unused password'));

        $existing = User::factory()->create(['email' => 'already-existing@example.test']);
        $pending = PendingRegistration::query()->create([
            'email' => $existing->email,
            'verified_at' => now('UTC'),
            'registration_expires_at' => now('UTC')->addDay(),
            'resend_count' => 0,
        ]);

        $this->assertNull($registrations->createUserFromPending((int) $pending->id, 'unused password'));
        Event::assertNotDispatched(UserRegistrationCompleted::class);
    }
}
