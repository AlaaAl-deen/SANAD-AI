<?php

namespace Tests\Feature\Audit;

use App\Modules\Audit\Models\AuditRetentionHold;
use App\Modules\Audit\Services\AuditRetentionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Audit\Concerns\InteractsWithAuditLogs;
use Tests\TestCase;

class AuditPurgeTest extends TestCase
{
    use InteractsWithAuditLogs;
    use RefreshDatabase;

    public function test_expired_security_rows_are_deleted_and_unexpired_rows_are_kept(): void
    {
        $expired = $this->insertExpiredSecurityAuditLog();
        $unexpired = $this->insertAuditLog([
            'category' => 'security',
            'occurred_at' => now('UTC')->subDay()->format('Y-m-d H:i:s'),
            'retain_until' => now('UTC')->addDay()->format('Y-m-d H:i:s'),
        ]);

        $result = $this->service()->purge();

        $this->assertSame(1, $result->logsDeleted);
        $this->assertEqualsCanonicalizing([$unexpired], DB::table('audit_logs')->pluck('id')->all());
        $this->assertNull($this->auditRow($expired));
    }

    public function test_non_security_rows_are_never_deleted(): void
    {
        $general = $this->insertAuditLog(['category' => 'general']);
        $medical = $this->insertAuditLog(['category' => 'medical']);
        $operational = $this->insertAuditLog(['category' => 'operational']);

        $this->service()->purge();

        $this->assertSame(3, DB::table('audit_logs')->count());
        $this->assertNotNull($this->auditRow($general));
        $this->assertNotNull($this->auditRow($medical));
        $this->assertNotNull($this->auditRow($operational));
    }

    public function test_an_active_hold_protects_an_expired_row(): void
    {
        $held = $this->insertExpiredSecurityAuditLog();

        DB::table('audit_retention_holds')->insert([
            'audit_log_id' => $held,
            'reason' => 'Investigation reference 200.',
            'placed_at' => now('UTC')->format('Y-m-d H:i:s'),
            'released_at' => null,
        ]);

        $result = $this->service()->purge();

        $this->assertSame(0, $result->logsDeleted);
        $this->assertSame(1, $result->heldSkipped);
        $this->assertNotNull($this->auditRow($held));
    }

    public function test_a_released_hold_is_deleted_with_its_expired_row(): void
    {
        $expired = $this->insertExpiredSecurityAuditLog();
        $holdId = DB::table('audit_retention_holds')->insertGetId([
            'audit_log_id' => $expired,
            'reason' => 'Investigation reference 201.',
            'placed_at' => now('UTC')->subDays(2)->format('Y-m-d H:i:s'),
            'released_at' => now('UTC')->subDay()->format('Y-m-d H:i:s'),
        ]);

        $result = $this->service()->purge();

        $this->assertSame(1, $result->logsDeleted);
        $this->assertSame(1, $result->holdsDeleted);
        $this->assertNull($this->auditRow($expired));
        $this->assertNull(AuditRetentionHold::query()->find($holdId));
    }

    public function test_dry_run_reports_counts_without_deleting(): void
    {
        $expired = $this->insertExpiredSecurityAuditLog();

        DB::table('audit_retention_holds')->insert([
            'audit_log_id' => $expired,
            'reason' => 'Investigation reference 202.',
            'placed_at' => now('UTC')->subDays(2)->format('Y-m-d H:i:s'),
            'released_at' => now('UTC')->subDay()->format('Y-m-d H:i:s'),
        ]);

        $result = $this->service()->purge(dryRun: true);

        $this->assertTrue($result->dryRun);
        $this->assertSame(1, $result->logsDeleted);
        $this->assertSame(1, $result->holdsDeleted);
        $this->assertNotNull($this->auditRow($expired));
        $this->assertSame(1, AuditRetentionHold::query()->count());
    }

    public function test_chunking_processes_every_eligible_row(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->insertExpiredSecurityAuditLog();
        }

        $result = $this->service()->purge(chunk: 2);

        $this->assertSame(5, $result->logsDeleted);
        $this->assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_counts_are_accurate_across_held_and_released_rows(): void
    {
        $this->insertExpiredSecurityAuditLog();
        $this->insertExpiredSecurityAuditLog();

        $released = $this->insertExpiredSecurityAuditLog();
        DB::table('audit_retention_holds')->insert([
            'audit_log_id' => $released,
            'reason' => 'Investigation reference 203.',
            'placed_at' => now('UTC')->subDays(2)->format('Y-m-d H:i:s'),
            'released_at' => now('UTC')->subDay()->format('Y-m-d H:i:s'),
        ]);

        $held = $this->insertExpiredSecurityAuditLog();
        DB::table('audit_retention_holds')->insert([
            'audit_log_id' => $held,
            'reason' => 'Investigation reference 204.',
            'placed_at' => now('UTC')->format('Y-m-d H:i:s'),
            'released_at' => null,
        ]);

        $result = $this->service()->purge();

        $this->assertSame(3, $result->logsDeleted);
        $this->assertSame(1, $result->holdsDeleted);
        $this->assertSame(1, $result->heldSkipped);
    }

    public function test_purge_is_idempotent(): void
    {
        $this->insertExpiredSecurityAuditLog();

        $this->assertSame(1, $this->service()->purge()->logsDeleted);
        $this->assertSame(0, $this->service()->purge()->logsDeleted);
    }

    public function test_the_purge_command_reports_results(): void
    {
        $this->insertExpiredSecurityAuditLog();

        $this->artisan('audit:purge')
            ->expectsOutputToContain('Audit purge completed.')
            ->expectsOutputToContain('Logs deleted: 1')
            ->assertExitCode(0);

        $this->assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_the_purge_command_supports_a_dry_run(): void
    {
        $id = $this->insertExpiredSecurityAuditLog();

        $this->artisan('audit:purge', ['--dry-run' => true])
            ->expectsOutputToContain('Audit purge dry run completed.')
            ->assertExitCode(0);

        $this->assertNotNull($this->auditRow($id));
    }

    public function test_the_purge_command_rejects_an_invalid_chunk_size(): void
    {
        $this->artisan('audit:purge', ['--chunk' => 0])
            ->expectsOutputToContain('The chunk size must be a positive integer.')
            ->assertExitCode(1);
    }

    private function service(): AuditRetentionService
    {
        return app(AuditRetentionService::class);
    }
}
