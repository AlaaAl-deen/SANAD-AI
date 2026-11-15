<?php

namespace Tests\Feature\Audit;

use App\Modules\Audit\Models\AuditRetentionHold;
use App\Modules\Audit\Services\AuditRetentionHoldService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Concerns\InteractsWithOperationsLog;
use Tests\Feature\Audit\Concerns\InteractsWithAuditLogs;
use Tests\TestCase;

class AuditRetentionHoldTest extends TestCase
{
    use InteractsWithAuditLogs;
    use InteractsWithOperationsLog;
    use RefreshDatabase;

    private AuditRetentionHoldService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useTemporaryOperationsLog();
        $this->service = app(AuditRetentionHoldService::class);
    }

    protected function tearDown(): void
    {
        $this->deleteOperationsLog();

        parent::tearDown();
    }

    public function test_placing_a_hold_creates_one_active_row(): void
    {
        $auditLogId = $this->insertAuditLog();

        $hold = $this->service->place($auditLogId, '  Investigation reference 123.  ', 7);

        $this->assertDatabaseHas('audit_retention_holds', [
            'audit_log_id' => $auditLogId,
            'reason' => 'Investigation reference 123.',
            'placed_by_user_id' => 7,
        ]);

        $this->assertNull($hold->released_at);
        $this->assertNotNull($hold->placed_at);
        $this->assertSame($hold->id, $this->service->activeFor($auditLogId)?->id);
    }

    public function test_operator_id_is_optional(): void
    {
        $auditLogId = $this->insertAuditLog();

        $hold = $this->service->place($auditLogId, 'Investigation reference 124.');

        $this->assertNull($hold->placed_by_user_id);
    }

    public function test_re_placing_updates_the_single_option_a_row(): void
    {
        $auditLogId = $this->insertAuditLog();

        $this->service->place($auditLogId, 'First reason.', 7);
        $second = $this->service->place($auditLogId, 'Second reason.', 8);

        $this->assertSame(1, AuditRetentionHold::query()->count());
        $this->assertSame('Second reason.', $second->fresh()->reason);
        $this->assertSame(8, $second->fresh()->placed_by_user_id);
        $this->assertNull($second->fresh()->released_at);
    }

    public function test_re_holding_after_release_overwrites_the_release_state(): void
    {
        $auditLogId = $this->insertAuditLog();

        $hold = $this->service->place($auditLogId, 'First reason.', 7);
        $this->service->release((int) $hold->id, 8);
        $this->assertNotNull($hold->fresh()->released_at);

        $reHeld = $this->service->place($auditLogId, 'Second reason.', 9);

        $this->assertSame(1, AuditRetentionHold::query()->count());
        $this->assertSame('Second reason.', $reHeld->fresh()->reason);
        $this->assertSame(9, $reHeld->fresh()->placed_by_user_id);
        $this->assertNull($reHeld->fresh()->released_at);
        $this->assertNull($reHeld->fresh()->released_by_user_id);
    }

    public function test_release_sets_the_release_fields_and_clears_the_active_hold(): void
    {
        $auditLogId = $this->insertAuditLog();
        $hold = $this->service->place($auditLogId, 'Investigation reference 125.', 7);

        $released = $this->service->release((int) $hold->id, 8);

        $this->assertNotNull($released->released_at);
        $this->assertSame(8, $released->released_by_user_id);
        $this->assertNull($this->service->activeFor($auditLogId));
    }

    public function test_releasing_an_already_released_hold_is_an_idempotent_no_op(): void
    {
        $auditLogId = $this->insertAuditLog();
        $hold = $this->service->place($auditLogId, 'Investigation reference 126.', 7);
        $released = $this->service->release((int) $hold->id, 8);

        $logAfterFirstRelease = $this->operationsLogContents();

        $again = $this->service->release((int) $hold->id, 9);

        $this->assertSame(
            $released->released_at->format('Y-m-d H:i:s'),
            $again->released_at->format('Y-m-d H:i:s'),
        );
        $this->assertSame(8, $again->released_by_user_id);
        $this->assertSame($logAfterFirstRelease, $this->operationsLogContents());
    }

    public function test_releasing_an_unknown_hold_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service->release(999999);
    }

    public function test_a_blank_reason_is_rejected(): void
    {
        $auditLogId = $this->insertAuditLog();

        foreach (['', '   '] as $reason) {
            try {
                $this->service->place($auditLogId, $reason);
                $this->fail('Expected a blank reason to be rejected.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_reason_longer_than_two_thousand_characters_is_rejected(): void
    {
        $auditLogId = $this->insertAuditLog();

        $this->expectException(InvalidArgumentException::class);

        $this->service->place($auditLogId, str_repeat('r', 2001));
    }

    public function test_a_reason_of_exactly_two_thousand_characters_is_accepted(): void
    {
        $auditLogId = $this->insertAuditLog();

        $hold = $this->service->place($auditLogId, str_repeat('r', 2000));

        $this->assertSame(2000, mb_strlen($hold->reason));
    }

    public function test_placing_a_hold_on_an_unknown_audit_log_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service->place(999999, 'Investigation reference 127.');
    }

    public function test_a_non_positive_operator_is_rejected(): void
    {
        $auditLogId = $this->insertAuditLog();

        $this->expectException(InvalidArgumentException::class);

        $this->service->place($auditLogId, 'Investigation reference 128.', 0);
    }

    public function test_operational_logs_contain_identifiers_only(): void
    {
        $auditLogId = $this->insertAuditLog();

        $hold = $this->service->place($auditLogId, 'SENSITIVE-INVESTIGATION-TEXT', 7);
        $this->service->release((int) $hold->id, 8);

        $log = $this->operationsLogContents();

        $this->assertStringContainsString('audit.hold.placed', $log);
        $this->assertStringContainsString('audit.hold.released', $log);
        $this->assertStringContainsString('audit_log_id', $log);
        $this->assertStringContainsString('hold_id', $log);
        $this->assertStringContainsString('operator_user_id', $log);
        $this->assertStringNotContainsString('SENSITIVE-INVESTIGATION-TEXT', $log);
    }

    public function test_the_hold_command_places_a_hold(): void
    {
        $auditLogId = $this->insertAuditLog();

        $this->artisan('audit:hold', [
            'auditLogId' => $auditLogId,
            '--reason' => 'Investigation reference 129.',
            '--actor' => 7,
        ])->assertExitCode(0);

        $this->assertSame(1, AuditRetentionHold::query()->where('audit_log_id', $auditLogId)->count());
    }

    public function test_the_hold_command_rejects_a_missing_reason(): void
    {
        $auditLogId = $this->insertAuditLog();

        $this->artisan('audit:hold', ['auditLogId' => $auditLogId])
            ->assertExitCode(1);

        $this->assertSame(0, AuditRetentionHold::query()->count());
    }

    public function test_the_hold_command_rejects_an_unknown_audit_log(): void
    {
        $this->artisan('audit:hold', [
            'auditLogId' => 999999,
            '--reason' => 'Investigation reference 130.',
        ])->assertExitCode(1);
    }

    public function test_the_release_command_releases_a_hold(): void
    {
        $auditLogId = $this->insertAuditLog();
        $hold = $this->service->place($auditLogId, 'Investigation reference 131.');

        $this->artisan('audit:release', [
            'holdId' => (int) $hold->id,
            '--actor' => 8,
        ])->assertExitCode(0);

        $this->assertNotNull($hold->fresh()->released_at);
    }

    public function test_the_release_command_rejects_an_unknown_hold(): void
    {
        $this->artisan('audit:release', ['holdId' => 999999])
            ->assertExitCode(1);
    }
}
