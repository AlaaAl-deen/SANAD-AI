<?php

namespace Tests\Feature\Audit;

use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditCategory;
use App\Modules\Audit\Data\AuditEvent;
use App\Support\Observability\CorrelationContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuditRecorderTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_inserts_a_row_with_the_expected_values(): void
    {
        $occurredAt = new DateTimeImmutable('2026-11-14 15:30:00', new DateTimeZone('+02:00'));

        $this->record(new AuditEvent(
            eventType: 'system.audit.recorded',
            category: AuditCategory::Security,
            actorType: 'user',
            actorId: 42,
            subjectType: 'patient',
            subjectId: 77,
            occurredAt: $occurredAt,
            ipAddress: '192.0.2.10',
            userAgent: 'agent/1.0',
            metadata: ['component' => 'auth', 'reason_code' => 'failed'],
            correlationId: '0192f0a0-0000-7000-8000-000000000000',
            attemptedIdentityHmac: str_repeat('a', 64),
        ));

        $row = DB::table('audit_logs')->first();

        $this->assertSame('system.audit.recorded', $row->event_type);
        $this->assertSame('security', $row->category);
        $this->assertSame('user', $row->actor_type);
        $this->assertSame(42, (int) $row->actor_id);
        $this->assertSame('patient', $row->subject_type);
        $this->assertSame('77', $row->subject_id);
        $this->assertSame(str_repeat('a', 64), $row->attempted_identity_hmac);
        $this->assertSame('0192f0a0-0000-7000-8000-000000000000', $row->correlation_id);
        $this->assertSame('192.0.2.10', $row->ip_address);
        $this->assertSame('agent/1.0', $row->user_agent);
        $this->assertSame('2026-11-14 13:30:00', $row->occurred_at);
        $this->assertSame('2027-01-13 13:30:00', $row->retain_until);
        $this->assertNotNull($row->created_at);
        $this->assertSame(['component' => 'auth', 'reason_code' => 'failed'], json_decode($row->metadata, true));
    }

    public function test_security_retention_is_occurred_at_plus_sixty_days(): void
    {
        $occurredAt = new DateTimeImmutable('2026-01-31 23:00:00', new DateTimeZone('UTC'));

        $this->record(new AuditEvent(
            eventType: 'system.audit.recorded',
            category: AuditCategory::Security,
            actorType: 'system',
            actorId: null,
            subjectType: null,
            subjectId: null,
            occurredAt: $occurredAt,
        ));

        $expected = $occurredAt->modify('+60 days')->format('Y-m-d H:i:s');

        $this->assertSame($expected, DB::table('audit_logs')->value('retain_until'));
    }

    public function test_non_security_categories_have_no_retention_date(): void
    {
        foreach ([AuditCategory::Medical, AuditCategory::Operational, AuditCategory::General] as $category) {
            DB::table('audit_logs')->delete();

            $this->record(new AuditEvent(
                eventType: 'system.audit.recorded',
                category: $category,
                actorType: 'system',
                actorId: null,
                subjectType: null,
                subjectId: null,
                occurredAt: new DateTimeImmutable('2026-11-14 12:00:00', new DateTimeZone('UTC')),
            ));

            $this->assertNull(DB::table('audit_logs')->value('retain_until'));
        }
    }

    public function test_metadata_is_sanitized_before_persistence(): void
    {
        $this->record($this->event([
            'metadata' => [
                'component' => 'auth',
                'unknown_key' => 'value',
                'raw_email' => 'person@example.test',
                'nested' => ['a' => 'b'],
            ],
        ]));

        $stored = json_decode((string) DB::table('audit_logs')->value('metadata'), true);

        $this->assertSame(['component' => 'auth'], $stored);
    }

    public function test_correlation_defaults_to_the_current_context(): void
    {
        $correlationId = '0192f0a0-0000-7000-8000-000000000001';
        app(CorrelationContext::class)->set($correlationId);

        $this->record($this->event(['correlationId' => null]));

        $this->assertSame($correlationId, DB::table('audit_logs')->value('correlation_id'));
    }

    public function test_an_explicit_correlation_id_is_preserved(): void
    {
        $explicit = '0192f0a0-0000-7000-8000-000000000002';

        $this->record($this->event(['correlationId' => $explicit]));

        $this->assertSame($explicit, DB::table('audit_logs')->value('correlation_id'));
    }

    public function test_the_user_agent_is_truncated_to_five_hundred_and_twelve_characters(): void
    {
        $this->record($this->event(['userAgent' => str_repeat('u', 900)]));

        $this->assertSame(512, strlen((string) DB::table('audit_logs')->value('user_agent')));
    }

    public function test_empty_metadata_is_stored_as_null(): void
    {
        $this->record($this->event(['metadata' => []]));

        $this->assertNull(DB::table('audit_logs')->value('metadata'));
    }

    public function test_no_raw_email_is_stored_anywhere_in_the_row(): void
    {
        $rawEmail = 'person@example.test';

        $this->record($this->event([
            'metadata' => ['raw_email' => $rawEmail, 'component' => 'auth'],
        ]));

        $row = (array) DB::table('audit_logs')->first();

        $this->assertStringNotContainsString($rawEmail, (string) json_encode($row));
    }

    private function record(AuditEvent $event): void
    {
        app(AuditRecorder::class)->record($event);
    }

    private function event(array $overrides = []): AuditEvent
    {
        $values = array_merge([
            'eventType' => 'system.audit.recorded',
            'category' => AuditCategory::Operational,
            'actorType' => 'system',
            'actorId' => null,
            'subjectType' => null,
            'subjectId' => null,
            'occurredAt' => new DateTimeImmutable('2026-11-14 12:00:00', new DateTimeZone('UTC')),
            'ipAddress' => null,
            'userAgent' => null,
            'metadata' => [],
            'correlationId' => null,
            'attemptedIdentityHmac' => null,
        ], $overrides);

        return new AuditEvent(
            eventType: $values['eventType'],
            category: $values['category'],
            actorType: $values['actorType'],
            actorId: $values['actorId'],
            subjectType: $values['subjectType'],
            subjectId: $values['subjectId'],
            occurredAt: $values['occurredAt'],
            ipAddress: $values['ipAddress'],
            userAgent: $values['userAgent'],
            metadata: $values['metadata'],
            correlationId: $values['correlationId'],
            attemptedIdentityHmac: $values['attemptedIdentityHmac'],
        );
    }
}
