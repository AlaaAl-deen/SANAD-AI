<?php

namespace Tests\Feature\UserManagement;

use App\Models\User;
use App\Modules\Identity\Events\UserRegistrationCompleted;
use App\Modules\UserManagement\Application\EnsurePersonalProfileForUser;
use App\Modules\UserManagement\Domain\PersonalProfileProvisioningResult;
use App\Modules\UserManagement\Domain\ReferencedAccountNotFound;
use App\Modules\UserManagement\Infrastructure\Logging\RegistrationProfileFailureLogger;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Mockery;
use Tests\TestCase;

class Wp03PersonalProfileProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_provisioning_creates_an_incomplete_profile_with_application_managed_timestamps(): void
    {
        $user = User::factory()->create();

        $result = app(EnsurePersonalProfileForUser::class)->execute((int) $user->id);

        $this->assertSame(PersonalProfileProvisioningResult::Created, $result);
        $profile = PersonalProfile::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame('incomplete', $profile->profile_completion_status);
        $this->assertNotNull($profile->created_at);
        $this->assertNotNull($profile->updated_at);
        $this->assertNull($profile->full_name);
        $this->assertNull($profile->date_of_birth);
        $this->assertNull($profile->gender);
        $this->assertNull($profile->address);
    }

    public function test_repeated_provisioning_does_not_overwrite_existing_profile_data(): void
    {
        $user = User::factory()->create();
        $profile = PersonalProfile::query()->forceCreate([
            'user_id' => $user->id,
            'full_name' => 'Owner supplied name',
            'profile_completion_status' => 'complete',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $result = app(EnsurePersonalProfileForUser::class)->execute((int) $user->id);

        $this->assertSame(PersonalProfileProvisioningResult::AlreadyPresent, $result);
        $this->assertSame('Owner supplied name', $profile->fresh()->full_name);
        $this->assertSame('complete', $profile->fresh()->profile_completion_status);
        $this->assertSame($profile->created_at->getTimestamp(), $profile->fresh()->created_at->getTimestamp());
        $this->assertSame($profile->updated_at->getTimestamp(), $profile->fresh()->updated_at->getTimestamp());
        $this->assertSame(1, PersonalProfile::query()->where('user_id', $user->id)->count());
    }

    public function test_provisioning_rejects_a_non_positive_account_identifier(): void
    {
        $this->expectException(InvalidArgumentException::class);
        app(EnsurePersonalProfileForUser::class)->execute(0);
    }

    public function test_registration_event_contains_only_the_approved_scalar_contract_and_utc_timestamp(): void
    {
        $event = new UserRegistrationCompleted(7, new \DateTimeImmutable('2026-11-16T12:00:00+03:00'));

        $this->assertSame(['user_id', 'occurred_at'], array_keys(get_object_vars($event)));
        $this->assertSame(7, $event->user_id);
        $this->assertInstanceOf(\DateTimeImmutable::class, $event->occurred_at);
        $this->assertSame('UTC', $event->occurred_at->getTimezone()->getName());
        $this->assertSame('2026-11-16T09:00:00+00:00', $event->occurred_at->format('Y-m-d\TH:i:sP'));
    }

    public function test_nonexistent_identity_account_is_reported_without_profile_creation(): void
    {
        try {
            app(EnsurePersonalProfileForUser::class)->execute(987654321);
            $this->fail('Expected the foreign key violation to be classified as a missing account.');
        } catch (ReferencedAccountNotFound) {
            $this->assertSame(0, PersonalProfile::query()->where('user_id', 987654321)->count());
        }
    }

    public function test_unrecognized_database_failure_is_rethrown_not_treated_as_duplicate_or_missing_account(): void
    {
        $user = User::factory()->create();
        DB::unprepared("CREATE TEMP TRIGGER wp03_force_profile_insert_failure BEFORE INSERT ON personal_profiles BEGIN SELECT RAISE(ABORT, 'injected database failure'); END");

        try {
            app(EnsurePersonalProfileForUser::class)->execute((int) $user->id);
            $this->fail('Expected the unrecognized database error to propagate.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('injected database failure', $exception->getMessage());
            $this->assertSame(0, PersonalProfile::query()->where('user_id', $user->id)->count());
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS wp03_force_profile_insert_failure');
        }
    }

    public function test_recovery_command_is_idempotent(): void
    {
        $user = User::factory()->create();

        $this->artisan('usermanagement:ensure-personal-profile', ['user_id' => $user->id])
            ->expectsOutput('created')
            ->assertExitCode(0);
        $this->artisan('usermanagement:ensure-personal-profile', ['user_id' => $user->id])
            ->expectsOutput('already_present')
            ->assertExitCode(0);

        $this->assertSame(1, PersonalProfile::query()->where('user_id', $user->id)->count());
    }

    public function test_recovery_command_reports_unknown_and_invalid_ids_using_only_contract_tokens(): void
    {
        $this->artisan('usermanagement:ensure-personal-profile', ['user_id' => 987654321])
            ->expectsOutput('account_not_found')
            ->assertExitCode(1);

        $this->artisan('usermanagement:ensure-personal-profile', ['user_id' => '0'])
            ->expectsOutput('failed')
            ->assertExitCode(2);
    }

    public function test_recovery_command_contains_warning_logger_failure(): void
    {
        $logger = Mockery::mock(RegistrationProfileFailureLogger::class);
        $logger->shouldReceive('warning')->once()->andThrow(new \RuntimeException('private logging failure'));
        $this->app->instance(RegistrationProfileFailureLogger::class, $logger);

        $this->artisan('usermanagement:ensure-personal-profile', ['user_id' => 987654321])
            ->expectsOutput('account_not_found')
            ->assertExitCode(1);
    }

    public function test_recovery_command_reports_unexpected_operation_failure_without_details(): void
    {
        $profiles = Mockery::mock(EnsurePersonalProfileForUser::class);
        $profiles->shouldReceive('execute')->once()->with(42)->andThrow(new \RuntimeException('private SQL detail'));
        $this->app->instance(EnsurePersonalProfileForUser::class, $profiles);
        $logger = Mockery::mock(RegistrationProfileFailureLogger::class);
        $logger->shouldReceive('error')->once();
        $this->app->instance(RegistrationProfileFailureLogger::class, $logger);

        $this->artisan('usermanagement:ensure-personal-profile', ['user_id' => '42'])
            ->expectsOutput('failed')
            ->doesntExpectOutput('private SQL detail')
            ->assertExitCode(1);
    }

    public function test_registration_event_is_consumed_only_after_transaction_commit(): void
    {
        $user = User::factory()->create();

        DB::transaction(function () use ($user): void {
            event(new UserRegistrationCompleted((int) $user->id, new \DateTimeImmutable('now', new \DateTimeZone('UTC'))));
            $this->assertDatabaseMissing('personal_profiles', ['user_id' => $user->id]);
        });

        $this->assertDatabaseHas('personal_profiles', ['user_id' => $user->id]);
    }

    public function test_registration_event_is_not_consumed_when_transaction_rolls_back(): void
    {
        $user = User::factory()->create();

        try {
            DB::transaction(function () use ($user): void {
                event(new UserRegistrationCompleted((int) $user->id, new \DateTimeImmutable('now', new \DateTimeZone('UTC'))));
                throw new \RuntimeException('rollback test');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('rollback test', $exception->getMessage());
        }

        $this->assertDatabaseMissing('personal_profiles', ['user_id' => $user->id]);
    }
}
