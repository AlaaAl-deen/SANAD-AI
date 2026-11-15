<?php

namespace Tests\Unit\Modules\Audit;

use App\Modules\Audit\Data\AuditCategory;
use App\Modules\Audit\Data\AuditEvent;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuditEventTest extends TestCase
{
    public function test_a_valid_event_exposes_its_values_and_converts_to_utc(): void
    {
        $occurredAt = new DateTimeImmutable('2026-11-14 15:00:00', new DateTimeZone('+03:00'));

        $event = $this->event([
            'occurredAt' => $occurredAt,
            'actorType' => 'user',
            'actorId' => 42,
            'subjectType' => 'patient',
            'subjectId' => 'abc-1',
            'ipAddress' => '192.0.2.10',
            'userAgent' => 'test-agent',
            'metadata' => ['component' => 'auth'],
            'attemptedIdentityHmac' => str_repeat('a', 64),
        ]);

        $this->assertSame('system.audit.recorded', $event->eventType);
        $this->assertSame(AuditCategory::Security, $event->category);
        $this->assertSame('user', $event->actorType);
        $this->assertSame(42, $event->actorId);
        $this->assertSame('patient', $event->subjectType);
        $this->assertSame('abc-1', $event->subjectId);
        $this->assertSame('UTC', $event->occurredAt->getTimezone()->getName());
        $this->assertSame('2026-11-14 12:00:00', $event->occurredAt->format('Y-m-d H:i:s'));
        $this->assertSame('192.0.2.10', $event->ipAddress);
        $this->assertSame(['component' => 'auth'], $event->metadata);
        $this->assertSame(str_repeat('a', 64), $event->attemptedIdentityHmac);
    }

    public function test_enum_values_are_exactly_the_approved_categories(): void
    {
        $this->assertSame(
            ['security', 'medical', 'operational', 'general'],
            array_map(static fn (AuditCategory $case): string => $case->value, AuditCategory::cases()),
        );
    }

    #[DataProvider('invalidEventTypes')]
    public function test_it_rejects_invalid_event_types(string $eventType): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->event(['eventType' => $eventType]);
    }

    public static function invalidEventTypes(): array
    {
        return [
            'uppercase' => ['System.Audit.Recorded'],
            'no dot' => ['recorded'],
            'empty segment' => ['system..recorded'],
            'leading dot' => ['.system.recorded'],
            'too many segments' => ['a.b.c.d.e.f.g'],
            'too long' => ['system.'.str_repeat('a', 100)],
            'spaces' => ['system.audit recorded'],
        ];
    }

    public function test_it_rejects_an_invalid_actor_type(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->event(['actorType' => 'robot']);
    }

    public function test_a_user_actor_requires_a_positive_actor_id(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->event(['actorType' => 'user', 'actorId' => null]);
    }

    public function test_system_and_guest_actors_reject_an_actor_id(): void
    {
        foreach (['system', 'guest'] as $actorType) {
            try {
                $this->event(['actorType' => $actorType, 'actorId' => 5]);
                $this->fail("Expected [{$actorType}] with an actor ID to be rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_subject_fields_must_both_be_set_or_both_be_null(): void
    {
        foreach ([
            ['subjectType' => 'patient', 'subjectId' => null],
            ['subjectType' => null, 'subjectId' => 'abc'],
        ] as $overrides) {
            try {
                $this->event($overrides);
                $this->fail('Expected a partial subject pair to be rejected.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_it_rejects_an_invalid_ip_address(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->event(['ipAddress' => '999.999.999.999']);
    }

    public function test_it_truncates_an_overlong_user_agent(): void
    {
        $event = $this->event(['userAgent' => str_repeat('u', 800)]);

        $this->assertSame(str_repeat('u', 512), $event->userAgent);
    }

    public function test_it_rejects_an_invalid_correlation_id(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->event(['correlationId' => 'not-a-uuid']);
    }

    public function test_it_rejects_an_invalid_attempted_identity_hmac(): void
    {
        foreach (['', str_repeat('A', 64), str_repeat('a', 63), str_repeat('g', 64)] as $hmac) {
            try {
                $this->event(['attemptedIdentityHmac' => $hmac]);
                $this->fail('Expected an invalid HMAC to be rejected.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function event(array $overrides = []): AuditEvent
    {
        $values = array_merge([
            'eventType' => 'system.audit.recorded',
            'category' => AuditCategory::Security,
            'actorType' => 'system',
            'actorId' => null,
            'subjectType' => null,
            'subjectId' => null,
            'occurredAt' => new DateTimeImmutable('2026-11-14 12:00:00', new DateTimeZone('UTC')),
            'ipAddress' => null,
            'userAgent' => null,
            'metadata' => [],
            'correlationId' => '0192f0a0-0000-7000-8000-000000000000',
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
