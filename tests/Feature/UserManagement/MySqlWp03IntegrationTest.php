<?php

namespace Tests\Feature\UserManagement;

use App\Models\User;
use App\Modules\Identity\Events\UserRegistrationCompleted;
use App\Modules\UserManagement\Application\EnsurePersonalProfileForUser;
use App\Modules\UserManagement\Domain\PersonalProfileProvisioningResult;
use App\Modules\UserManagement\Domain\ReferencedAccountNotFound;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Support\Facades\DB;
use Tests\Support\MySqlIntegrationTestCase;

class MySqlWp03IntegrationTest extends MySqlIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (env('SANAD_MYSQL_TESTING') !== '1' || DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Run the MySQL suite with phpunit.mysql.xml against sanad_ai_test.');
        }

        if (DB::connection()->getDatabaseName() !== 'sanad_ai_test') {
            $this->fail('WP03 MySQL integration is permitted only against sanad_ai_test.');
        }
    }

    public function test_after_commit_event_creates_profile_and_rollback_suppresses_it(): void
    {
        $user = User::factory()->create();

        try {
            DB::transaction(function () use ($user): void {
                event(new UserRegistrationCompleted((int) $user->id, new \DateTimeImmutable('now', new \DateTimeZone('UTC'))));
                $this->assertDatabaseMissing('personal_profiles', ['user_id' => $user->id]);
            });
            $this->assertDatabaseHas('personal_profiles', ['user_id' => $user->id]);
            PersonalProfile::query()->where('user_id', $user->id)->delete();

            try {
                DB::transaction(function () use ($user): void {
                    event(new UserRegistrationCompleted((int) $user->id, new \DateTimeImmutable('now', new \DateTimeZone('UTC'))));
                    throw new \RuntimeException('rollback');
                });
            } catch (\RuntimeException $exception) {
                $this->assertSame('rollback', $exception->getMessage());
            }

            $this->assertDatabaseMissing('personal_profiles', ['user_id' => $user->id]);
        } finally {
            PersonalProfile::query()->where('user_id', $user->id)->delete();
            $user->delete();
        }
    }

    public function test_mysql_duplicate_and_foreign_key_classification_are_narrow(): void
    {
        $user = User::factory()->create();

        try {
            $this->assertSame(PersonalProfileProvisioningResult::Created, app(EnsurePersonalProfileForUser::class)->execute((int) $user->id));
            $this->assertSame(PersonalProfileProvisioningResult::AlreadyPresent, app(EnsurePersonalProfileForUser::class)->execute((int) $user->id));

            try {
                app(EnsurePersonalProfileForUser::class)->execute(9_876_543_210);
                $this->fail('Expected an exact MySQL foreign-key violation to identify a missing account.');
            } catch (ReferencedAccountNotFound) {
                $this->assertTrue(true);
            }

            $this->artisan('usermanagement:ensure-personal-profile', ['user_id' => 9_876_543_210])
                ->expectsOutput('account_not_found')
                ->assertExitCode(1);
        } finally {
            PersonalProfile::query()->where('user_id', $user->id)->delete();
            $user->delete();
        }
    }

    public function test_independent_mysql_processes_resolve_a_real_unique_key_race(): void
    {
        $user = User::factory()->create();
        $barrierPrefix = sys_get_temp_dir().DIRECTORY_SEPARATOR.'wp03-profile-race-'.bin2hex(random_bytes(12));
        $worker = base_path('tests/Fixtures/wp03_profile_race_worker.php');
        $processes = [];

        try {
            foreach ([1, 2] as $_) {
                $pipes = [];
                $process = proc_open([PHP_BINARY, $worker, (string) $user->id, $barrierPrefix], [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ], $pipes, base_path());

                if (! is_resource($process)) {
                    $this->fail('Could not start an independent MySQL race worker.');
                }

                fclose($pipes[0]);
                $processes[] = ['process' => $process, 'pipes' => $pipes];
            }

            $deadline = microtime(true) + 25;
            while (count(glob($barrierPrefix.'.ready.*') ?: []) < 2 && microtime(true) < $deadline) {
                usleep(10_000);
            }

            $this->assertCount(2, glob($barrierPrefix.'.ready.*') ?: [], 'Both independent workers must reach the insert barrier.');
            file_put_contents($barrierPrefix.'.release', 'release', LOCK_EX);

            $results = [];
            foreach ($processes as $entry) {
                $stdout = stream_get_contents($entry['pipes'][1]);
                $stderr = stream_get_contents($entry['pipes'][2]);
                fclose($entry['pipes'][1]);
                fclose($entry['pipes'][2]);
                $exitCode = proc_close($entry['process']);
                $this->assertSame(0, $exitCode, 'Race worker failed: '.trim((string) $stderr));
                $results[] = trim((string) $stdout);
            }

            sort($results);
            $this->assertSame(['already_present', 'created'], $results);
            $this->assertSame(1, PersonalProfile::query()->where('user_id', $user->id)->count());
        } finally {
            if (! is_file($barrierPrefix.'.release')) {
                @file_put_contents($barrierPrefix.'.release', 'release', LOCK_EX);
            }

            foreach ($processes as $entry) {
                if (is_resource($entry['process'])) {
                    @proc_terminate($entry['process']);
                    @proc_close($entry['process']);
                }
            }

            foreach (glob($barrierPrefix.'.*') ?: [] as $marker) {
                if (str_starts_with($marker, $barrierPrefix.'.')) {
                    @unlink($marker);
                }
            }

            PersonalProfile::query()->where('user_id', $user->id)->delete();
            $user->delete();
        }
    }
}
