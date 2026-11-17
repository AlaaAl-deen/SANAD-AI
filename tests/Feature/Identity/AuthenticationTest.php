<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\PendingRegistration;
use App\Modules\Identity\Services\LoginPasswordVerifier;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_user_can_sign_in_with_a_regenerated_session_and_sign_out(): void
    {
        $this->withoutVite();
        $user = User::factory()->create(['email' => 'active@example.test', 'password' => Hash::make('correct password')]);
        $this->completeProfileFor($user);

        $this->post(route('identity.login.store'), ['email' => $user->email, 'password' => 'correct password'])
            ->assertRedirect(route('identity.home'));

        $this->assertAuthenticatedAs($user);
        $this->get(route('identity.home'))->assertOk();
        $this->post(route('identity.logout'))->assertRedirect(route('identity.login'));
        $this->assertGuest();
    }

    public function test_inactive_and_suspended_accounts_cannot_sign_in(): void
    {
        $this->withoutVite();
        foreach (['inactive', 'suspended'] as $status) {
            $user = User::factory()->create(['email' => $status.'@example.test', 'password' => Hash::make('correct password')]);
            $user->forceFill(['status' => $status])->save();

            $this->post(route('identity.login.store'), ['email' => $user->email, 'password' => 'correct password'])
                ->assertSessionHasErrors('email');
            $this->assertGuest();
        }
    }

    public function test_failed_login_audit_stores_only_the_attempted_identity_hmac(): void
    {
        $this->withoutVite();
        $email = 'not-a-user@example.test';
        $this->post(route('identity.login.store'), ['email' => $email, 'password' => 'not the password'])
            ->assertSessionHasErrors('email');

        $event = AuditLog::query()->where('event_type', 'identity.login.failed')->firstOrFail();
        $this->assertSame(64, strlen((string) $event->attempted_identity_hmac));
        $this->assertStringNotContainsString($email, json_encode($event->toArray(), JSON_THROW_ON_ERROR));
    }

    public function test_authenticated_requests_are_rejected_after_account_suspension(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $this->actingAs($user);
        User::query()->whereKey($user->getKey())->update(['status' => 'suspended']);

        $this->get(route('identity.home'))->assertRedirect(route('identity.login'));
        $this->assertGuest();
    }

    public function test_passwords_over_72_utf8_bytes_are_rejected(): void
    {
        $this->withoutVite();
        $pending = PendingRegistration::query()->create([
            'email' => 'person@example.test',
            'registration_expires_at' => now()->addHours(24),
            'verified_at' => now(),
        ]);
        $this->withSession(['identity.pending_registration_id' => $pending->getKey()]);

        $this->post(route('identity.registration.password.store'), [
            'password' => str_repeat('é', 37),
            'password_confirmation' => str_repeat('é', 37),
        ])->assertSessionHasErrors('password');
        $this->assertDatabaseMissing('users', ['email' => 'person@example.test']);
    }

    public function test_three_failed_attempts_block_only_the_same_identity_and_ip_key(): void
    {
        $this->withoutVite();
        $first = User::factory()->create(['email' => 'first@example.test', 'password' => Hash::make('correct password')]);
        $second = User::factory()->create(['email' => 'second@example.test', 'password' => Hash::make('correct password')]);

        foreach ([1, 2, 3] as $_) {
            $this->post(route('identity.login.store'), ['email' => $first->email, 'password' => 'wrong password'])
                ->assertSessionHasErrors('email');
        }

        $this->post(route('identity.login.store'), ['email' => $first->email, 'password' => 'correct password'])
            ->assertSessionHasErrors('email');
        $this->post(route('identity.login.store'), ['email' => $second->email, 'password' => 'correct password'])
            ->assertRedirect(route('identity.home'));

        $this->assertAuthenticatedAs($second);
    }

    public function test_a_72_byte_ascii_login_password_reaches_password_verification(): void
    {
        $this->withoutVite();
        $password = str_repeat('a', 72);
        $verifier = Mockery::mock(LoginPasswordVerifier::class);
        $verifier->shouldReceive('verify')
            ->once()
            ->withArgs(fn (?User $user, string $submitted): bool => $user === null && strlen($submitted) === 72)
            ->andReturn(false);
        $this->app->instance(LoginPasswordVerifier::class, $verifier);

        $response = $this->post(route('identity.login.store'), [
            'email' => 'person@example.test',
            'password' => $password,
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertSame('The sign in details are invalid or temporarily unavailable.', session('errors')->first('email'));
        $this->assertGuest();
    }

    public function test_over_limit_ascii_and_multibyte_passwords_are_rejected_before_verification(): void
    {
        $this->withoutVite();
        $verifier = Mockery::mock(LoginPasswordVerifier::class);
        $verifier->shouldNotReceive('verify');
        $this->app->instance(LoginPasswordVerifier::class, $verifier);

        foreach ([str_repeat('a', 73), str_repeat('é', 37)] as $password) {
            $response = $this->post(route('identity.login.store'), [
                'email' => 'person@example.test',
                'password' => $password,
            ]);

            $response->assertSessionHasErrors('email');
            $this->assertSame('The sign in details are invalid or temporarily unavailable.', session('errors')->first('email'));
            $this->assertGuest();
        }
    }

    public function test_over_limit_passwords_count_toward_the_identity_and_ip_login_limit(): void
    {
        $this->withoutVite();
        $user = User::factory()->create([
            'email' => 'limited@example.test',
            'password' => Hash::make('correct password'),
        ]);
        $verifier = Mockery::mock(LoginPasswordVerifier::class);
        $verifier->shouldNotReceive('verify');
        $this->app->instance(LoginPasswordVerifier::class, $verifier);

        foreach ([1, 2, 3] as $_) {
            $response = $this->post(route('identity.login.store'), [
                'email' => $user->email,
                'password' => str_repeat('x', 73),
            ]);

            $response->assertSessionHasErrors('email');
            $this->assertSame('The sign in details are invalid or temporarily unavailable.', session('errors')->first('email'));
        }

        $response = $this->post(route('identity.login.store'), [
            'email' => $user->email,
            'password' => 'correct password',
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertSame('The sign in details are invalid or temporarily unavailable.', session('errors')->first('email'));
        $this->assertGuest();
    }

    private function completeProfileFor(User $user): void
    {
        $profile = PersonalProfile::query()->create([
            'user_id' => $user->getKey(),
            'full_name' => 'Test User',
            'date_of_birth' => '1990-01-01',
            'gender' => 'female',
        ]);
        $contract = app(InitialRoleSelectionContract::class);
        $contract->replaceForProfile((int) $profile->getKey(), ['patient']);

        DB::transaction(function () use ($profile, $contract): void {
            $lockedProfile = PersonalProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();
            $this->assertTrue($contract->hasValidInitialSelectionForCompletion((int) $lockedProfile->getKey()));
            $lockedProfile->profile_completion_status = 'complete';
            $lockedProfile->save();
        });
    }
}
