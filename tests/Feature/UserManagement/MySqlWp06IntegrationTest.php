<?php

namespace Tests\Feature\UserManagement;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MySqlIntegrationTestCase;

class MySqlWp06IntegrationTest extends MySqlIntegrationTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('SANAD_MYSQL_TESTING') !== '1' || DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Run the MySQL suite with phpunit.mysql.xml against sanad_ai_test.');
        }

        if (DB::connection()->getDatabaseName() !== 'sanad_ai_test') {
            $this->fail('WP06 MySQL integration is permitted only against sanad_ai_test.');
        }

        foreach (['patient_number_counters', 'patient_profiles', 'personal_profiles', 'users'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Apply the approved migrations to the isolated MySQL test schema before running WP06 integration tests.');
            }
        }
    }

    public function test_wp06_tables_use_innodb_and_patient_number_constraints_match_the_approved_format(): void
    {
        $database = DB::connection()->getDatabaseName();
        $engines = DB::select(
            'SELECT TABLE_NAME AS table_name, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (?, ?, ?) ORDER BY TABLE_NAME',
            [$database, 'patient_number_counters', 'patient_profiles', 'users'],
        );
        $byTable = [];
        foreach ($engines as $row) {
            $byTable[$row->table_name] = $row->engine;
        }
        $this->assertSame('InnoDB', $byTable['patient_number_counters'] ?? null);
        $this->assertSame('InnoDB', $byTable['patient_profiles'] ?? null);
        $this->assertSame('InnoDB', $byTable['users'] ?? null);

        $number = DB::selectOne(
            'SELECT COLUMN_TYPE AS column_type, IS_NULLABLE AS is_nullable FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$database, 'patient_profiles', 'patient_number'],
        );
        $this->assertNotNull($number);
        $this->assertSame('varchar(10)', strtolower($number->column_type));
        $this->assertSame('NO', $number->is_nullable);

        $unique = DB::select(
            'SELECT INDEX_NAME AS index_name, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS columns_list FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND NON_UNIQUE = 0 GROUP BY INDEX_NAME ORDER BY INDEX_NAME',
            [$database, 'patient_profiles'],
        );
        $uniqueColumns = array_map(static fn (object $row): string => (string) $row->columns_list, $unique);
        $this->assertContains('personal_profile_id', $uniqueColumns);
        $this->assertContains('patient_number', $uniqueColumns);

        $foreignKeys = DB::select(
            'SELECT COLUMN_NAME AS column_name, REFERENCED_TABLE_NAME AS referenced_table, REFERENCED_COLUMN_NAME AS referenced_column FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY COLUMN_NAME',
            [$database, 'patient_profiles'],
        );
        $byColumn = [];
        foreach ($foreignKeys as $row) {
            $byColumn[$row->column_name] = [$row->referenced_table, $row->referenced_column];
        }
        $this->assertSame(['personal_profiles', 'id'], $byColumn['personal_profile_id'] ?? null);
        $this->assertSame(['users', 'id'], $byColumn['created_by_user_id'] ?? null);
    }

    public function test_independent_mysql_workers_reserve_unique_patient_numbers_concurrently(): void
    {
        $lastIssued = (int) DB::table('patient_number_counters')->where('sequence_name', 'patient')->value('last_issued_number');
        if ($lastIssued > 999993) {
            $this->markTestSkipped('Dedicated MySQL test counter is too close to the approved maximum for a six-worker concurrency test.');
        }

        $barrierPrefix = sys_get_temp_dir().DIRECTORY_SEPARATOR.'wp06-number-race-'.bin2hex(random_bytes(12));
        $worker = base_path('tests/Fixtures/wp06_patient_number_worker.php');
        $processes = [];
        $workerIds = ['a', 'b', 'c', 'd', 'e', 'f'];

        try {
            foreach ($workerIds as $workerId) {
                $pipes = [];
                $process = proc_open([PHP_BINARY, $worker, $barrierPrefix, $workerId], [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ], $pipes, base_path());

                if (! is_resource($process)) {
                    $this->fail('Could not start an independent patient-number allocation worker.');
                }

                fclose($pipes[0]);
                $processes[] = ['process' => $process, 'pipes' => $pipes];
            }

            $deadline = microtime(true) + 30;
            while (count(glob($barrierPrefix.'.ready.*') ?: []) < count($workerIds) && microtime(true) < $deadline) {
                usleep(10_000);
            }
            $this->assertCount(count($workerIds), glob($barrierPrefix.'.ready.*') ?: [], 'All workers must reach the start barrier.');
            file_put_contents($barrierPrefix.'.release', 'release', LOCK_EX);

            $numbers = [];
            foreach ($processes as $entry) {
                $stdout = stream_get_contents($entry['pipes'][1]);
                $stderr = stream_get_contents($entry['pipes'][2]);
                fclose($entry['pipes'][1]);
                fclose($entry['pipes'][2]);
                $exitCode = proc_close($entry['process']);
                $this->assertSame(0, $exitCode, 'Patient-number worker failed: '.trim((string) $stderr));
                $numbers[] = trim((string) $stdout);
            }

            $this->assertCount(count($workerIds), array_unique($numbers));
            foreach ($numbers as $number) {
                $this->assertMatchesRegularExpression('/^PAT-[0-9]{6}$/', $number);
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
        }
    }
}
