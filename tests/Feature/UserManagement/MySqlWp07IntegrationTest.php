<?php

namespace Tests\Feature\UserManagement;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MySqlIntegrationTestCase;

class MySqlWp07IntegrationTest extends MySqlIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (env('SANAD_MYSQL_TESTING') !== '1' || DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Run the MySQL suite with phpunit.mysql.xml against sanad_ai_test.');
        }

        if (DB::connection()->getDatabaseName() !== 'sanad_ai_test') {
            $this->fail('WP07 MySQL integration is permitted only against sanad_ai_test.');
        }

        foreach (['caregiver_profiles', 'personal_profiles'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Apply approved migrations to the isolated MySQL test schema before WP07 integration tests.');
            }
        }
    }

    public function test_caregiver_table_uses_innodb_and_approved_key_and_timestamp_constraints(): void
    {
        $database = DB::connection()->getDatabaseName();
        $table = DB::selectOne(
            'SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
            [$database, 'caregiver_profiles'],
        );
        $this->assertSame('InnoDB', $table->engine ?? null);

        $columns = DB::select(
            'SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
            [$database, 'caregiver_profiles'],
        );
        $byName = [];
        foreach ($columns as $column) {
            $byName[$column->name] = [$column->type, $column->nullable];
        }
        $this->assertSame('bigint unsigned', strtolower($byName['personal_profile_id'][0] ?? ''));
        $this->assertSame('NO', $byName['personal_profile_id'][1] ?? null);
        $this->assertSame('NO', $byName['created_at'][1] ?? null);
        $this->assertSame('NO', $byName['updated_at'][1] ?? null);

        $unique = DB::selectOne(
            'SELECT INDEX_NAME AS index_name FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ? AND NON_UNIQUE = 0 AND INDEX_NAME <> ? LIMIT 1',
            [$database, 'caregiver_profiles', 'personal_profile_id', 'PRIMARY'],
        );
        $this->assertNotNull($unique);

        $foreignKey = DB::selectOne(
            'SELECT REFERENCED_TABLE_NAME AS referenced_table, REFERENCED_COLUMN_NAME AS referenced_column FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
            [$database, 'caregiver_profiles', 'personal_profile_id'],
        );
        $this->assertSame('personal_profiles', $foreignKey->referenced_table ?? null);
        $this->assertSame('id', $foreignKey->referenced_column ?? null);
    }
}
