<?php

namespace Tests\Unit\Modules\Audit;

use Tests\TestCase;

class AuditConfigTest extends TestCase
{
    public function test_security_retention_is_sixty_days(): void
    {
        $this->assertSame(60, config('audit.retention.security_days'));
    }

    public function test_metadata_allowlist_contains_exactly_the_approved_keys(): void
    {
        $this->assertSame([
            'component',
            'reason_code',
            'status_from',
            'status_to',
            'auth_method',
            'template',
            'delivery_attempt',
            'error_class',
            'duration_ms',
            'request_method',
            'request_path',
            'queue',
            'hold_id',
            'retention_days',
            'profile_id',
            'caregiver_id',
            'outcome',
        ], config('audit.metadata.allowed_keys'));
    }

    public function test_metadata_limits_are_the_approved_values(): void
    {
        $this->assertSame(20, config('audit.metadata.max_keys'));
        $this->assertSame(8192, config('audit.metadata.max_bytes'));
        $this->assertSame(500, config('audit.metadata.max_string_length'));
    }

    public function test_metadata_denylist_contains_the_approved_keywords(): void
    {
        $this->assertSame([
            'password',
            'passwd',
            'secret',
            'token',
            'authorization',
            'cookie',
            'session',
            'email',
            'otp',
            'code',
            'hash',
            'key',
            'credential',
        ], config('audit.metadata.denied_keywords'));
    }

    public function test_hmac_key_is_environment_driven_and_has_no_secret_default(): void
    {
        $source = file_get_contents(config_path('audit.php'));

        $this->assertStringContainsString("env('AUDIT_IDENTITY_HMAC_KEY')", $source);
        $this->assertStringContainsString('AUDIT_IDENTITY_HMAC_KEY=', file_get_contents(base_path('.env.example')));
        $this->assertStringNotContainsString('testing-only-audit-identity-hmac-key', $source);
        $this->assertSame(env('AUDIT_IDENTITY_HMAC_KEY'), config('audit.identity_hmac_key'));
    }

    public function test_purge_and_operations_defaults(): void
    {
        $this->assertSame(500, config('audit.purge.chunk'));
        $this->assertSame('02:30', config('audit.purge.schedule_time'));
        $this->assertSame('operations', config('audit.operations_channel'));
    }

    public function test_operations_channel_is_daily_with_thirty_day_retention(): void
    {
        $channel = config('logging.channels.operations');

        $this->assertSame('daily', $channel['driver']);
        $this->assertSame(30, $channel['days']);
    }
}
