<?php

namespace Tests\Unit\Modules\Audit;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Models\AuditRetentionHold;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\Feature\Audit\Concerns\InteractsWithAuditLogs;
use Tests\TestCase;

class AuditLogModelTest extends TestCase
{
    use InteractsWithAuditLogs;
    use RefreshDatabase;

    public function test_it_uses_the_audit_logs_table_and_has_no_updated_at(): void
    {
        $this->insertAuditLog();

        $log = AuditLog::query()->firstOrFail();

        $this->assertSame('audit_logs', $log->getTable());
        $this->assertFalse($log->usesTimestamps());
        $this->assertArrayNotHasKey('updated_at', $log->getAttributes());
    }

    public function test_it_casts_metadata_and_timestamps(): void
    {
        $this->insertAuditLog([
            'metadata' => json_encode(['component' => 'tests']),
            'occurred_at' => '2026-11-14 12:00:00',
        ]);

        $log = AuditLog::query()->firstOrFail();

        $this->assertSame(['component' => 'tests'], $log->metadata);
        $this->assertSame('2026-11-14 12:00:00', $log->occurred_at->format('Y-m-d H:i:s'));
        $this->assertNotNull($log->created_at);
    }

    public function test_guarded_attributes_are_not_mass_assignable(): void
    {
        // AuditLog is guarded on id/created_at rather than totally guarded so that
        // update() still reaches the updating event and throws LogicException.
        // Fill therefore discards those two attributes silently.
        $log = (new AuditLog)->fill([
            'id' => 99,
            'created_at' => '2026-01-01 00:00:00',
            'actor_type' => 'guest',
        ]);

        $this->assertNull($log->id);
        $this->assertNull($log->created_at);
        $this->assertSame('guest', $log->actor_type);
    }

    public function test_model_level_updates_are_rejected(): void
    {
        $this->insertAuditLog();
        $log = AuditLog::query()->firstOrFail();

        $this->expectException(LogicException::class);

        $log->update(['actor_type' => 'guest']);
    }

    public function test_model_level_deletes_are_rejected(): void
    {
        $this->insertAuditLog();
        $log = AuditLog::query()->firstOrFail();

        $this->expectException(LogicException::class);

        $log->delete();
    }

    public function test_the_hold_relation_resolves(): void
    {
        $auditLogId = $this->insertAuditLog();

        AuditRetentionHold::query()->create([
            'audit_log_id' => $auditLogId,
            'reason' => 'Investigation reference 123.',
            'placed_by_user_id' => 7,
        ]);

        $log = AuditLog::query()->findOrFail($auditLogId);

        $this->assertInstanceOf(AuditRetentionHold::class, $log->retentionHold);
        $this->assertSame($auditLogId, $log->retentionHold->audit_log_id);
    }

    public function test_a_hold_can_be_created_and_updated_without_touching_the_audit_row(): void
    {
        $auditLogId = $this->insertAuditLog();
        $before = (array) $this->auditRow($auditLogId);

        $hold = AuditRetentionHold::query()->create([
            'audit_log_id' => $auditLogId,
            'reason' => 'Initial reason.',
            'placed_by_user_id' => 7,
        ]);

        $hold->update([
            'reason' => 'Updated reason.',
            'placed_by_user_id' => 8,
            'released_at' => now('UTC'),
            'released_by_user_id' => 9,
        ]);

        $this->assertSame('Updated reason.', $hold->fresh()->reason);
        $this->assertSame($before, (array) $this->auditRow($auditLogId));
    }
}
