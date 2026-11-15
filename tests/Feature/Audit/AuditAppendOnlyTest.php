<?php

namespace Tests\Feature\Audit;

use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditCategory;
use App\Modules\Audit\Data\AuditEvent;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Services\AuditRetentionHoldService;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\Feature\Audit\Concerns\InteractsWithAuditLogs;
use Tests\TestCase;

class AuditAppendOnlyTest extends TestCase
{
    use InteractsWithAuditLogs;
    use RefreshDatabase;

    public function test_the_recorder_inserts_a_row_that_the_model_cannot_update_or_delete(): void
    {
        app(AuditRecorder::class)->record(new AuditEvent(
            eventType: 'system.audit.recorded',
            category: AuditCategory::Operational,
            actorType: 'system',
            actorId: null,
            subjectType: null,
            subjectId: null,
            occurredAt: new DateTimeImmutable('now', new \DateTimeZone('UTC')),
        ));

        $log = AuditLog::query()->firstOrFail();

        try {
            $log->update(['actor_type' => 'guest']);
            $this->fail('Expected a model update to be rejected.');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        try {
            $log->delete();
            $this->fail('Expected a model delete to be rejected.');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(1, AuditLog::query()->count());
    }

    public function test_placing_and_releasing_a_hold_never_modifies_the_audit_row(): void
    {
        $auditLogId = $this->insertAuditLog();
        $before = (array) $this->auditRow($auditLogId);

        $service = app(AuditRetentionHoldService::class);
        $hold = $service->place($auditLogId, 'Investigation reference 789.', 7);

        $this->assertSame($before, (array) $this->auditRow($auditLogId));

        $service->release((int) $hold->id, 8);

        $this->assertSame($before, (array) $this->auditRow($auditLogId));
    }
}
