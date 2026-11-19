<?php

namespace Tests\Feature\AccessControl;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MySqlIntegrationTestCase;

class MySqlAccessControlSchemaTest extends MySqlIntegrationTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('SANAD_MYSQL_TESTING') !== '1' || DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Run the MySQL suite with phpunit.mysql.xml against sanad_ai_test.');
        }

        if (DB::connection()->getDatabaseName() !== 'sanad_ai_test') {
            $this->fail('AccessControl MySQL verification is permitted only against sanad_ai_test.');
        }

        foreach (['users', 'roles', 'permissions', 'role_permissions', 'account_roles'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Apply approved migrations to the isolated MySQL test schema before AccessControl integration tests.');
            }
        }
    }

    public function test_access_control_tables_use_innodb_and_preserve_account_key_compatibility(): void
    {
        $database = DB::connection()->getDatabaseName();
        $tables = DB::select(
            'SELECT TABLE_NAME AS table_name, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (?, ?, ?, ?, ?) ORDER BY TABLE_NAME',
            [$database, 'users', 'roles', 'permissions', 'role_permissions', 'account_roles'],
        );
        $engines = [];
        foreach ($tables as $table) {
            $engines[$table->table_name] = $table->engine;
        }

        foreach (['users', 'roles', 'permissions', 'role_permissions', 'account_roles'] as $table) {
            $this->assertSame('InnoDB', $engines[$table] ?? null);
        }

        $accountKey = DB::selectOne(
            'SELECT COLUMN_TYPE AS column_type FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$database, 'account_roles', 'user_id'],
        );
        $this->assertSame('bigint unsigned', strtolower($accountKey->column_type ?? ''));

        $foreignKey = DB::selectOne(
            'SELECT REFERENCED_TABLE_NAME AS referenced_table, REFERENCED_COLUMN_NAME AS referenced_column FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
            [$database, 'account_roles', 'user_id'],
        );
        $this->assertSame('users', $foreignKey->referenced_table ?? null);
        $this->assertSame('id', $foreignKey->referenced_column ?? null);
    }
}
