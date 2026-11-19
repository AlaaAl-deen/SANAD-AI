<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Identity\Models\PendingRegistration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MySqlIntegrationTestCase;
use Tests\Support\MySqlTestDatabaseGuard;

class MySqlIdentityIntegrationTest extends MySqlIntegrationTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('SANAD_MYSQL_TESTING') !== '1' || DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Run the MySQL suite with phpunit.mysql.xml against sanad_ai_test.');
        }
    }

    public function test_identity_schema_has_expected_mysql_defaults_and_session_index(): void
    {
        $user = User::query()->forceCreate([
            'name' => null,
            'email' => 'schema@example.test',
            'password' => 'long test password',
        ]);

        $this->assertSame('active', $user->fresh()->status);
        $this->assertTrue(Schema::hasColumn('users', 'status'));
        $this->assertTrue(Schema::hasColumn('pending_registrations', 'token_hash'));
        $this->assertTrue(collect(Schema::getIndexes('sessions'))->contains(fn (array $index): bool => in_array('user_id', $index['columns'], true)));
    }

    public function test_user_email_uniqueness_uses_the_configured_mysql_collation(): void
    {
        User::query()->forceCreate([
            'name' => null,
            'email' => 'CaseSensitive@example.test',
            'password' => 'long test password',
        ]);

        try {
            User::query()->forceCreate([
                'name' => null,
                'email' => 'casesensitive@example.test',
                'password' => 'long test password',
            ]);
            $this->fail('The configured case-insensitive MySQL collation should reject a case-only duplicate.');
        } catch (QueryException) {
            $this->assertSame(1, User::query()->count());
        }
    }

    public function test_pending_email_uniqueness_prevents_parallel_registration_records(): void
    {
        PendingRegistration::query()->create([
            'email' => 'CaseSensitive@example.test',
            'registration_expires_at' => now()->addHours(24),
        ]);

        try {
            PendingRegistration::query()->create([
                'email' => 'casesensitive@example.test',
                'registration_expires_at' => now()->addHours(24),
            ]);
            $this->fail('The configured MySQL collation should reject a case-only pending email duplicate.');
        } catch (QueryException) {
            $this->assertSame(1, PendingRegistration::query()->count());
        }
    }

    public function test_concurrent_first_registration_attempts_cannot_create_duplicate_rows(): void
    {
        $email = 'race@example.test';
        $connectionConfig = config('database.connections.mysql_testing');
        config(['database.connections.identity_race' => $connectionConfig]);
        MySqlTestDatabaseGuard::assertConnectionUsesTestingConfiguration('identity_race');
        DB::purge('identity_race');
        $writer = DB::connection('identity_race');
        $writer->beginTransaction();
        $writer->table('pending_registrations')->insert([
            'email' => $email,
            'registration_expires_at' => now()->addHours(24),
            'resend_count' => 1,
            'last_sent_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $pipes = [];
        $process = proc_open([
            PHP_BINARY,
            '-d',
            'xdebug.mode=off',
            base_path('tests/Fixtures/mysql_pending_registration_insert.php'),
            $email,
        ], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());

        if (! is_resource($process)) {
            $writer->rollBack();
            $this->fail('Could not start the concurrent MySQL registration worker.');
        }

        fclose($pipes[0]);

        try {
            $this->assertSame("connected\n", fgets($pipes[1]));
            usleep(200_000);
            $writer->commit();
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);

            $this->assertSame("duplicate\n", $stdout, $stderr);
            $this->assertSame(2, $exitCode);
            $this->assertSame(1, $writer->table('pending_registrations')->where('email', $email)->count());
        } finally {
            if ($writer->transactionLevel() > 0) {
                $writer->rollBack();
            }

            $writer->table('pending_registrations')->where('email', $email)->delete();
        }
    }

    public function test_concurrent_resend_waits_for_the_locked_counter_and_cannot_bypass_cooldown(): void
    {
        $email = 'resend-race@example.test';
        $connectionConfig = config('database.connections.mysql_testing');
        config(['database.connections.identity_resend_race' => $connectionConfig]);
        MySqlTestDatabaseGuard::assertConnectionUsesTestingConfiguration('identity_resend_race');
        DB::purge('identity_resend_race');
        $writer = DB::connection('identity_resend_race');
        $writer->table('pending_registrations')->insert([
            'email' => $email,
            'registration_expires_at' => now()->addHours(24),
            'resend_count' => 2,
            'last_sent_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $writer->beginTransaction();
        $writer->table('pending_registrations')->where('email', $email)->lockForUpdate()->first();

        $process = proc_open([
            PHP_BINARY,
            '-d',
            'xdebug.mode=off',
            base_path('tests/Fixtures/mysql_pending_registration_insert.php'),
            $email,
            'resend',
        ], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());

        if (! is_resource($process)) {
            $writer->rollBack();
            $writer->table('pending_registrations')->where('email', $email)->delete();
            $this->fail('Could not start the concurrent MySQL resend worker.');
        }

        fclose($pipes[0]);

        try {
            $this->assertSame("connected\n", fgets($pipes[1]));
            usleep(200_000);
            $writer->commit();
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);

            $this->assertSame("completed\n", $stdout, $stderr);
            $this->assertSame(0, $exitCode);
            $this->assertSame(2, (int) $writer->table('pending_registrations')->where('email', $email)->value('resend_count'));
        } finally {
            if ($writer->transactionLevel() > 0) {
                $writer->rollBack();
            }

            $writer->table('pending_registrations')->where('email', $email)->delete();
        }
    }
}
