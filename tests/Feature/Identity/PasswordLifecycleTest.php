<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Events\AccountSuspended;
use App\Modules\Identity\Listeners\RevokeSuspendedAccountAccess;
use App\Modules\Notifications\Contracts\AuthenticationEmailDispatcher;
use App\Modules\Notifications\Data\AuthenticationEmailMessage;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class PasswordLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_change_requires_current_password_and_revokes_other_sessions_and_tokens(): void
    {
        $this->withoutVite();
        $user = User::factory()->create(['password' => Hash::make('old password')]);
        $this->completeProfileFor($user);
        $token = $user->createToken('test')->plainTextToken;
        $this->actingAs($user);
        \DB::table('sessions')->insert([
            'id' => 'another-session', 'user_id' => $user->getKey(), 'payload' => '', 'last_activity' => now()->timestamp,
        ]);

        $this->put(route('identity.password.change'), [
            'current_password' => 'old password',
            'password' => 'new password value',
            'password_confirmation' => 'new password value',
        ])->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($user);
        $this->assertTrue(Hash::check('new password value', $user->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'another-session']);
        if (config('session.driver') === 'database') {
            $this->assertDatabaseHas('sessions', ['id' => session()->getId(), 'user_id' => $user->getKey()]);
        }
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $user->getKey()]);
        $this->assertNotSame('', $token);
    }

    public function test_logout_from_all_devices_requires_current_password_and_revokes_sessions_and_tokens(): void
    {
        $this->withoutVite();
        $user = User::factory()->create(['password' => Hash::make('old password')]);
        $this->completeProfileFor($user);
        $user->createToken('test');
        $this->actingAs($user);
        \DB::table('sessions')->insert([
            'id' => 'another-session', 'user_id' => $user->getKey(), 'payload' => '', 'last_activity' => now()->timestamp,
        ]);

        $this->post(route('identity.logout-all'), ['current_password' => 'wrong'])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseHas('sessions', ['id' => 'another-session']);

        $this->post(route('identity.logout-all'), ['current_password' => 'old password'])
            ->assertRedirect(route('identity.login'));

        $this->assertGuest();
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->getKey()]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $user->getKey()]);
    }

    public function test_inactive_accounts_receive_no_password_reset_email(): void
    {
        $this->withoutVite();
        $user = User::factory()->create(['email' => 'inactive@example.test']);
        $user->forceFill(['status' => 'inactive'])->save();
        $dispatcher = Mockery::mock(AuthenticationEmailDispatcher::class);
        $dispatcher->shouldNotReceive('send');
        $this->app->instance(AuthenticationEmailDispatcher::class, $dispatcher);

        $this->post(route('identity.password.email'), ['email' => $user->email])
            ->assertSessionHas('status');

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $event = AuditLog::query()->where('event_type', 'identity.password_reset.requested')->firstOrFail();
        $this->assertSame(64, strlen((string) $event->attempted_identity_hmac));
        $this->assertStringNotContainsString($user->email, json_encode($event->toArray(), JSON_THROW_ON_ERROR));
    }

    public function test_active_account_password_reset_uses_notifications_and_is_single_use(): void
    {
        $this->withoutVite();
        $user = User::factory()->create(['email' => 'active@example.test', 'password' => Hash::make('old password')]);
        $user->createToken('test');
        \DB::table('sessions')->insert([
            'id' => 'reset-session', 'user_id' => $user->getKey(), 'payload' => '', 'last_activity' => now()->timestamp,
        ]);
        $message = null;
        $dispatcher = Mockery::mock(AuthenticationEmailDispatcher::class);
        $dispatcher->shouldReceive('send')->once()->with(Mockery::on(function (AuthenticationEmailMessage $value) use (&$message): bool {
            $message = $value;

            return true;
        }));
        $this->app->instance(AuthenticationEmailDispatcher::class, $dispatcher);

        $this->post(route('identity.password.email'), ['email' => $user->email])->assertSessionHas('status');
        $this->assertInstanceOf(AuthenticationEmailMessage::class, $message);
        $parts = explode('/', (string) parse_url($message->actionUrl, PHP_URL_PATH));
        $token = end($parts);
        $this->assertNotSame($token, \DB::table('password_reset_tokens')->where('email', $user->email)->value('token'));

        $this->get(route('identity.password.reset', ['token' => $token]))
            ->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->post(route('identity.password.update', ['token' => $token]), [
            'email' => $user->email,
            'password' => 'brand new secure password',
            'password_confirmation' => 'brand new secure password',
        ])->assertRedirect(route('identity.login'));

        $this->assertTrue(Hash::check('brand new secure password', $user->fresh()->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->getKey()]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $user->getKey()]);
        $this->post(route('identity.password.update', ['token' => $token]), [
            'email' => $user->email,
            'password' => 'another new secure password',
            'password_confirmation' => 'another new secure password',
        ])->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('brand new secure password', $user->fresh()->password));
    }

    public function test_suspension_event_synchronously_revokes_sessions_and_tokens(): void
    {
        $user = User::factory()->create();
        $user->createToken('test');
        \DB::table('sessions')->insert([
            'id' => 'suspended-session', 'user_id' => $user->getKey(), 'payload' => '', 'last_activity' => now()->timestamp,
        ]);

        $this->app->make(RevokeSuspendedAccountAccess::class)->handle(new AccountSuspended((int) $user->getKey()));

        $this->assertDatabaseMissing('sessions', ['user_id' => $user->getKey()]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $user->getKey()]);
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
