<?php

namespace Tests\Feature\UserManagement;

use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\PersonalProfile;
use App\Modules\UserManagement\Models\PersonalProfileRoleSelection;
use Illuminate\Support\Facades\DB;
use Tests\Support\MySqlIntegrationTestCase;

class MySqlWp05IntegrationTest extends MySqlIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (env('SANAD_MYSQL_TESTING') !== '1' || DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Run the MySQL suite with phpunit.mysql.xml against sanad_ai_test.');
        }

        if (DB::connection()->getDatabaseName() !== 'sanad_ai_test') {
            $this->fail('WP05 MySQL integration is permitted only against sanad_ai_test.');
        }
    }

    public function test_wp05_table_uses_innodb_and_approved_mysql_constraints(): void
    {
        $database = DB::connection()->getDatabaseName();
        $tables = DB::select(
            'SELECT TABLE_NAME AS table_name, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (?, ?) ORDER BY TABLE_NAME',
            [$database, 'personal_profiles', 'personal_profile_role_selections'],
        );

        $this->assertSame([
            ['table_name' => 'personal_profile_role_selections', 'engine' => 'InnoDB'],
            ['table_name' => 'personal_profiles', 'engine' => 'InnoDB'],
        ], array_map(static fn (object $row): array => (array) $row, $tables));

        $columns = DB::select(
            'SELECT COLUMN_NAME AS column_name, COLUMN_TYPE AS column_type, IS_NULLABLE AS is_nullable, COLUMN_DEFAULT AS column_default FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
            [$database, 'personal_profile_role_selections'],
        );
        $byColumn = [];

        foreach ($columns as $column) {
            $byColumn[$column->column_name] = $column;
        }

        $this->assertSame('bigint unsigned', $byColumn['id']->column_type);
        $this->assertSame('bigint unsigned', $byColumn['personal_profile_id']->column_type);
        $this->assertSame('varchar(16)', $byColumn['role']->column_type);

        foreach (['personal_profile_id', 'role', 'created_at', 'updated_at'] as $column) {
            $this->assertSame('NO', $byColumn[$column]->is_nullable);
        }

        foreach (['created_at', 'updated_at'] as $column) {
            $this->assertNull($byColumn[$column]->column_default);
        }

        $foreignKey = DB::selectOne(
            'SELECT k.REFERENCED_TABLE_NAME AS referenced_table, k.REFERENCED_COLUMN_NAME AS referenced_column, r.DELETE_RULE AS delete_rule FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.TABLE_SCHEMA = ? AND k.TABLE_NAME = ? AND k.COLUMN_NAME = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL',
            [$database, 'personal_profile_role_selections', 'personal_profile_id'],
        );
        $this->assertNotNull($foreignKey);
        $this->assertSame('personal_profiles', $foreignKey->referenced_table);
        $this->assertSame('id', $foreignKey->referenced_column);
        $this->assertSame('RESTRICT', strtoupper($foreignKey->delete_rule));

        $uniqueIndex = DB::selectOne(
            'SELECT INDEX_NAME AS index_name, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS indexed_columns FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND NON_UNIQUE = 0 AND INDEX_NAME <> ? GROUP BY INDEX_NAME',
            [$database, 'personal_profile_role_selections', 'PRIMARY'],
        );
        $this->assertNotNull($uniqueIndex);
        $this->assertSame('personal_profile_id,role', $uniqueIndex->indexed_columns);
    }

    public function test_role_replacement_and_completion_serialize_on_the_personal_profile_row(): void
    {
        $profile = PersonalProfile::query()->create([
            'profile_completion_status' => 'incomplete',
        ]);
        $contract = app(InitialRoleSelectionContract::class);
        $contract->replaceForProfile((int) $profile->id, ['patient']);
        $barrierPrefix = sys_get_temp_dir().DIRECTORY_SEPARATOR.'wp05-role-race-'.bin2hex(random_bytes(12));
        $worker = base_path('tests/Fixtures/wp05_role_completion_race_worker.php');
        $processes = [];

        try {
            foreach (['complete', 'replace'] as $operation) {
                $pipes = [];
                $process = proc_open([PHP_BINARY, $worker, $operation, (string) $profile->id, $barrierPrefix], [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ], $pipes, base_path());

                if (! is_resource($process)) {
                    $this->fail('Could not start an independent WP05 synchronization worker.');
                }

                fclose($pipes[0]);
                $processes[] = ['process' => $process, 'pipes' => $pipes];
            }

            $deadline = microtime(true) + 25;
            while (count(glob($barrierPrefix.'.ready.*') ?: []) < 2 && microtime(true) < $deadline) {
                usleep(10_000);
            }

            $this->assertCount(2, glob($barrierPrefix.'.ready.*') ?: [], 'Both independent workers must reach the start barrier.');
            file_put_contents($barrierPrefix.'.release', 'release', LOCK_EX);

            $results = [];
            foreach ($processes as $entry) {
                $stdout = stream_get_contents($entry['pipes'][1]);
                $stderr = stream_get_contents($entry['pipes'][2]);
                fclose($entry['pipes'][1]);
                fclose($entry['pipes'][2]);
                $exitCode = proc_close($entry['process']);
                $this->assertSame(0, $exitCode, 'WP05 race worker failed: '.trim((string) $stderr));
                $results[] = trim((string) $stdout);
            }

            sort($results);
            $this->assertContains($results, [
                ['completed', 'rejected_complete'],
                ['completed', 'replaced'],
            ]);

            $this->assertSame('complete', $profile->fresh()->profile_completion_status);
            $finalRoles = $profile->fresh()->roleSelections()->orderBy('role')->pluck('role')->all();
            $this->assertContains($finalRoles, [['patient'], ['caregiver']]);

            if (in_array('replaced', $results, true)) {
                $this->assertSame(['caregiver'], $finalRoles);
            } else {
                $this->assertSame(['patient'], $finalRoles);
            }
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

            PersonalProfileRoleSelection::query()->where('personal_profile_id', $profile->id)->delete();
            $profile->delete();
        }
    }
}
