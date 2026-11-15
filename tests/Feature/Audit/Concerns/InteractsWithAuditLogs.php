<?php

namespace Tests\Feature\Audit\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait InteractsWithAuditLogs
{
    protected function insertAuditLog(array $overrides = []): int
    {
        return DB::table('audit_logs')->insertGetId(array_merge([
            'event_type' => 'system.audit.recorded',
            'category' => 'operational',
            'actor_type' => 'system',
            'actor_id' => null,
            'subject_type' => null,
            'subject_id' => null,
            'attempted_identity_hmac' => null,
            'correlation_id' => (string) Str::uuid7(),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test-agent',
            'metadata' => json_encode(['component' => 'tests']),
            'occurred_at' => now('UTC')->format('Y-m-d H:i:s'),
            'retain_until' => null,
        ], $overrides));
    }

    protected function insertExpiredSecurityAuditLog(array $overrides = []): int
    {
        return $this->insertAuditLog(array_merge([
            'category' => 'security',
            'occurred_at' => now('UTC')->subDays(61)->format('Y-m-d H:i:s'),
            'retain_until' => now('UTC')->subDay()->format('Y-m-d H:i:s'),
        ], $overrides));
    }

    protected function auditRow(int $id): ?object
    {
        return DB::table('audit_logs')->where('id', $id)->first();
    }
}
