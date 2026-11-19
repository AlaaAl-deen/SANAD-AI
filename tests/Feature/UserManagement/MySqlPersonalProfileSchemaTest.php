<?php

namespace Tests\Feature\UserManagement;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MySqlIntegrationTestCase;

class MySqlPersonalProfileSchemaTest extends MySqlIntegrationTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('SANAD_MYSQL_TESTING') !== '1' || DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Run with SANAD_MYSQL_TESTING=1 against an isolated MySQL test database.');
        }

        $database = DB::connection()->getDatabaseName();

        if ($database !== 'sanad_ai_test') {
            $this->fail('MySQL schema verification is allowed only against sanad_ai_test.');
        }
    }

    public function test_wp02_tables_use_innodb_and_have_expected_mysql_columns_keys_and_foreign_keys(): void
    {
        $database = DB::connection()->getDatabaseName();
        $tables = DB::select(
            'SELECT TABLE_NAME AS table_name, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (?, ?) ORDER BY TABLE_NAME',
            [$database, 'personal_profiles', 'profile_phone_numbers'],
        );

        $this->assertSame([
            ['table_name' => 'personal_profiles', 'engine' => 'InnoDB'],
            ['table_name' => 'profile_phone_numbers', 'engine' => 'InnoDB'],
        ], array_map(static fn (object $row): array => (array) $row, $tables));

        $wp02AndWp05Tables = DB::select(
            'SELECT TABLE_NAME AS table_name FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (?, ?, ?, ?, ?, ?) ORDER BY TABLE_NAME',
            [$database, 'personal_profiles', 'profile_phone_numbers', 'personal_profile_role_selections', 'patient_number_counters', 'patient_profiles', 'caregiver_profiles'],
        );
        $this->assertSame([
            'caregiver_profiles',
            'patient_number_counters',
            'patient_profiles',
            'personal_profiles',
            'profile_phone_numbers',
        ], array_values(array_map(
            static fn (object $row): string => $row->table_name,
            array_filter(
                $wp02AndWp05Tables,
                static fn (object $row): bool => $row->table_name !== 'personal_profile_role_selections',
            ),
        )));

        $columns = DB::select(
            'SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name, COLUMN_TYPE AS column_type, IS_NULLABLE AS is_nullable, COLUMN_DEFAULT AS column_default FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (?, ?) ORDER BY TABLE_NAME, ORDINAL_POSITION',
            [$database, 'personal_profiles', 'profile_phone_numbers'],
        );
        $byColumn = [];

        foreach ($columns as $column) {
            $byColumn[$column->table_name][$column->column_name] = $column;
        }

        $this->assertSame('bigint unsigned', $byColumn['personal_profiles']['id']->column_type);
        $this->assertSame('bigint unsigned', $byColumn['personal_profiles']['user_id']->column_type);
        $this->assertSame('varchar(16)', $byColumn['personal_profiles']['gender']->column_type);
        $this->assertSame('varchar(16)', $byColumn['personal_profiles']['profile_completion_status']->column_type);
        $this->assertSame('text', $byColumn['personal_profiles']['address']->column_type);
        $this->assertSame('bigint unsigned', $byColumn['profile_phone_numbers']['personal_profile_id']->column_type);
        $this->assertSame('varchar(32)', $byColumn['profile_phone_numbers']['phone_number']->column_type);
        $this->assertSame('YES', $byColumn['personal_profiles']['user_id']->is_nullable);
        $this->assertSame('NO', $byColumn['profile_phone_numbers']['phone_number']->is_nullable);
        $this->assertSame('incomplete', $byColumn['personal_profiles']['profile_completion_status']->column_default);

        $checkConstraints = DB::select(
            'SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ? AND TABLE_NAME IN (?, ?) AND CONSTRAINT_TYPE = ?',
            [$database, 'personal_profiles', 'profile_phone_numbers', 'CHECK'],
        );
        $this->assertCount(0, $checkConstraints);

        foreach (['personal_profiles', 'profile_phone_numbers'] as $table) {
            foreach (['created_at', 'updated_at'] as $timestamp) {
                $this->assertSame('timestamp', $byColumn[$table][$timestamp]->column_type);
                $this->assertSame('NO', $byColumn[$table][$timestamp]->is_nullable);
                $this->assertNull($byColumn[$table][$timestamp]->column_default);
            }
        }

        $constraints = DB::select(
            'SELECT k.TABLE_NAME AS table_name, k.COLUMN_NAME AS column_name, k.REFERENCED_TABLE_NAME AS referenced_table, k.REFERENCED_COLUMN_NAME AS referenced_column, r.DELETE_RULE AS delete_rule FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.TABLE_SCHEMA = ? AND k.TABLE_NAME IN (?, ?) AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.TABLE_NAME, k.COLUMN_NAME',
            [$database, 'personal_profiles', 'profile_phone_numbers'],
        );
        $this->assertCount(2, $constraints);
        $foreignKeys = array_map(static fn (object $row): array => [
            $row->table_name,
            $row->column_name,
            $row->referenced_table,
            $row->referenced_column,
            strtoupper($row->delete_rule),
        ], $constraints);
        $this->assertSame([
            ['personal_profiles', 'user_id', 'users', 'id', 'RESTRICT'],
            ['profile_phone_numbers', 'personal_profile_id', 'personal_profiles', 'id', 'RESTRICT'],
        ], $foreignKeys);

        $indexes = DB::select(
            'SELECT TABLE_NAME AS table_name, INDEX_NAME AS index_name, NON_UNIQUE AS non_unique, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS columns_in_index FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (?, ?) GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE ORDER BY TABLE_NAME, INDEX_NAME',
            [$database, 'personal_profiles', 'profile_phone_numbers'],
        );
        $uniqueIndexes = array_map(static fn (object $index): array => [
            $index->table_name,
            (int) $index->non_unique,
            $index->columns_in_index,
        ], array_filter($indexes, static fn (object $index): bool => (int) $index->non_unique === 0 && $index->index_name !== 'PRIMARY'));

        $this->assertContains(['personal_profiles', 0, 'user_id'], $uniqueIndexes);
        $this->assertContains(['profile_phone_numbers', 0, 'personal_profile_id,phone_number'], $uniqueIndexes);
    }
}
