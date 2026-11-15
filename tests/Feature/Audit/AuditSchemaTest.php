<?php

namespace Tests\Feature\Audit;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Audit\Concerns\InteractsWithAuditLogs;
use Tests\TestCase;

class AuditSchemaTest extends TestCase
{
    use InteractsWithAuditLogs;
    use RefreshDatabase;

    public function test_audit_logs_has_the_exact_expected_columns(): void
    {
        $columns = collect(Schema::getColumns('audit_logs'))->keyBy('name');

        $this->assertSame([
            'id', 'event_type', 'category', 'actor_type', 'actor_id',
            'subject_type', 'subject_id', 'attempted_identity_hmac',
            'correlation_id', 'ip_address', 'user_agent', 'metadata',
            'occurred_at', 'retain_until', 'created_at',
        ], $columns->keys()->all());
    }

    public function test_audit_logs_column_types_and_nullability_are_correct(): void
    {
        $columns = collect(Schema::getColumns('audit_logs'))->keyBy('name');

        $expectedTypes = [
            'id' => 'integer',
            'event_type' => 'varchar',
            'category' => 'varchar',
            'actor_type' => 'varchar',
            'actor_id' => 'integer',
            'subject_type' => 'varchar',
            'subject_id' => 'varchar',
            'attempted_identity_hmac' => 'varchar',
            'correlation_id' => 'varchar',
            'ip_address' => 'varchar',
            'user_agent' => 'varchar',
            'metadata' => 'text',
            'occurred_at' => 'datetime',
            'retain_until' => 'datetime',
            'created_at' => 'datetime',
        ];

        $nullable = [
            'actor_id', 'subject_type', 'subject_id',
            'attempted_identity_hmac', 'ip_address', 'user_agent',
            'metadata', 'retain_until',
        ];

        foreach ($expectedTypes as $name => $type) {
            $this->assertSame($type, $columns[$name]['type_name'], "Unexpected type for [{$name}].");
        }

        foreach ($columns as $name => $column) {
            $this->assertSame(
                in_array($name, $nullable, true),
                $column['nullable'],
                "Unexpected nullability for [{$name}].",
            );
        }
    }

    public function test_audit_logs_primary_key_and_created_at_default(): void
    {
        $columns = collect(Schema::getColumns('audit_logs'))->keyBy('name');

        $this->assertTrue($columns['id']['auto_increment']);
        $this->assertStringContainsString('CURRENT_TIMESTAMP', strtoupper((string) $columns['created_at']['default']));

        $indexes = collect(Schema::getIndexes('audit_logs'))->keyBy('name');

        $this->assertTrue($indexes['primary']['primary']);
        $this->assertSame(['id'], $indexes['primary']['columns']);
    }

    public function test_audit_logs_has_the_seven_named_indexes_and_no_unique_constraint(): void
    {
        $indexes = collect(Schema::getIndexes('audit_logs'))->keyBy('name');

        $expected = [
            'audit_logs_event_type_occurred_at_index' => ['event_type', 'occurred_at'],
            'audit_logs_category_occurred_at_index' => ['category', 'occurred_at'],
            'audit_logs_actor_index' => ['actor_type', 'actor_id', 'occurred_at'],
            'audit_logs_subject_index' => ['subject_type', 'subject_id', 'occurred_at'],
            'audit_logs_attempted_identity_hmac_index' => ['attempted_identity_hmac'],
            'audit_logs_correlation_id_index' => ['correlation_id'],
            'audit_logs_retain_until_index' => ['retain_until'],
        ];

        foreach ($expected as $name => $columns) {
            $this->assertArrayHasKey($name, $indexes);
            $this->assertSame($columns, $indexes[$name]['columns']);
            $this->assertFalse($indexes[$name]['unique']);
        }

        $this->assertCount(1 + count($expected), $indexes);
        $this->assertSame(['primary'], $indexes->filter(fn (array $index): bool => $index['unique'])->keys()->all());
    }

    public function test_audit_logs_has_no_foreign_keys(): void
    {
        $this->assertSame([], Schema::getForeignKeys('audit_logs'));
    }

    public function test_holds_table_has_the_option_a_unique_constraint_and_active_index(): void
    {
        $indexes = collect(Schema::getIndexes('audit_retention_holds'))->keyBy('name');

        $this->assertTrue($indexes['audit_retention_holds_audit_log_id_unique']['unique']);
        $this->assertSame(['audit_log_id'], $indexes['audit_retention_holds_audit_log_id_unique']['columns']);
        $this->assertFalse($indexes['audit_retention_holds_released_at_index']['unique']);
        $this->assertSame(['released_at'], $indexes['audit_retention_holds_released_at_index']['columns']);
    }

    public function test_holds_table_has_a_restrict_foreign_key_to_audit_logs(): void
    {
        $foreignKeys = Schema::getForeignKeys('audit_retention_holds');

        $this->assertCount(1, $foreignKeys);
        $this->assertSame(['audit_log_id'], $foreignKeys[0]['columns']);
        $this->assertSame('audit_logs', $foreignKeys[0]['foreign_table']);
        $this->assertSame(['id'], $foreignKeys[0]['foreign_columns']);
        $this->assertSame('restrict', $foreignKeys[0]['on_delete']);
    }

    public function test_the_holds_reason_column_is_required(): void
    {
        $columns = collect(Schema::getColumns('audit_retention_holds'))->keyBy('name');

        $this->assertFalse($columns['reason']['nullable']);
    }

    public function test_an_active_hold_prevents_deleting_its_audit_log(): void
    {
        $auditLogId = $this->insertAuditLog();

        DB::table('audit_retention_holds')->insert([
            'audit_log_id' => $auditLogId,
            'reason' => 'Investigation reference 456.',
            'placed_at' => now('UTC')->format('Y-m-d H:i:s'),
        ]);

        $this->expectException(QueryException::class);

        DB::table('audit_logs')->where('id', $auditLogId)->delete();
    }

    public function test_both_migrations_roll_back_cleanly(): void
    {
        $logs = require database_path('migrations/2026_11_14_000001_create_audit_logs_table.php');
        $holds = require database_path('migrations/2026_11_14_000002_create_audit_retention_holds_table.php');

        $holds->down();

        $this->assertFalse(Schema::hasTable('audit_retention_holds'));
        $this->assertTrue(Schema::hasTable('audit_logs'));

        $logs->down();

        $this->assertFalse(Schema::hasTable('audit_logs'));
    }
}
