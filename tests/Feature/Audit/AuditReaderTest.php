<?php

namespace Tests\Feature\Audit;

use App\Modules\Audit\Contracts\AuditReader;
use App\Modules\Audit\Data\AuditHistoryQuery;
use App\Modules\Audit\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Tests\Feature\Audit\Concerns\InteractsWithAuditLogs;
use Tests\TestCase;

class AuditReaderTest extends TestCase
{
    use InteractsWithAuditLogs;
    use RefreshDatabase;

    public function test_it_returns_rows_by_correlation_id_ordered_newest_first(): void
    {
        $correlationId = '0192f0a0-0000-7000-8000-000000000010';
        $otherCorrelationId = '0192f0a0-0000-7000-8000-000000000011';

        $oldest = $this->insertAuditLog([
            'correlation_id' => $correlationId,
            'occurred_at' => '2026-11-14 10:00:00',
        ]);
        $newest = $this->insertAuditLog([
            'correlation_id' => $correlationId,
            'occurred_at' => '2026-11-14 12:00:00',
        ]);
        $this->insertAuditLog([
            'correlation_id' => $otherCorrelationId,
            'occurred_at' => '2026-11-14 11:00:00',
        ]);

        $rows = $this->reader()->byCorrelationId($correlationId);

        $this->assertInstanceOf(Collection::class, $rows);
        $this->assertSame([$newest, $oldest], $rows->pluck('id')->all());
        $this->assertContainsOnlyInstancesOf(AuditLog::class, $rows->all());
    }

    public function test_rows_with_equal_occurred_at_are_ordered_by_id_descending(): void
    {
        $correlationId = '0192f0a0-0000-7000-8000-000000000020';

        $first = $this->insertAuditLog([
            'correlation_id' => $correlationId,
            'occurred_at' => '2026-11-14 12:00:00',
        ]);
        $second = $this->insertAuditLog([
            'correlation_id' => $correlationId,
            'occurred_at' => '2026-11-14 12:00:00',
        ]);
        $third = $this->insertAuditLog([
            'correlation_id' => $correlationId,
            'occurred_at' => '2026-11-14 12:00:00',
        ]);

        $this->assertSame(
            [$third, $second, $first],
            $this->reader()->byCorrelationId($correlationId)->pluck('id')->all(),
        );
    }

    public function test_it_returns_rows_for_a_subject(): void
    {
        $subjectId = 42;

        $match = $this->insertAuditLog([
            'subject_type' => 'patient',
            'subject_id' => (string) $subjectId,
        ]);
        $this->insertAuditLog([
            'subject_type' => 'patient',
            'subject_id' => '99',
        ]);
        $this->insertAuditLog([
            'subject_type' => 'appointment',
            'subject_id' => (string) $subjectId,
        ]);
        $this->insertAuditLog();

        $rows = $this->reader()->forSubject('patient', $subjectId);

        $this->assertSame([$match], $rows->pluck('id')->all());
    }

    public function test_it_accepts_a_string_subject_id(): void
    {
        $match = $this->insertAuditLog([
            'subject_type' => 'patient',
            'subject_id' => 'abc-123',
        ]);

        $this->assertSame(
            [$match],
            $this->reader()->forSubject('patient', 'abc-123')->pluck('id')->all(),
        );
    }

    public function test_it_returns_rows_for_an_actor(): void
    {
        $match = $this->insertAuditLog([
            'actor_type' => 'user',
            'actor_id' => 7,
        ]);
        $this->insertAuditLog([
            'actor_type' => 'user',
            'actor_id' => 8,
        ]);
        $this->insertAuditLog([
            'actor_type' => 'system',
            'actor_id' => null,
        ]);

        $rows = $this->reader()->forActor('user', 7);

        $this->assertSame([$match], $rows->pluck('id')->all());
    }

    public function test_it_does_not_return_a_system_actor_for_a_user_query_with_the_same_id(): void
    {
        $this->insertAuditLog([
            'actor_type' => 'system',
            'actor_id' => null,
        ]);

        $this->assertCount(0, $this->reader()->forActor('user', 1));
    }

    public function test_the_default_limit_is_two_hundred(): void
    {
        $this->insertMany(205);

        $this->assertCount(200, $this->reader()->byCorrelationId($this->correlationId()));
    }

    public function test_the_limit_is_capped_at_five_hundred(): void
    {
        $this->insertMany(505);

        $this->assertCount(500, $this->reader()->byCorrelationId($this->correlationId(), 501));
        $this->assertCount(500, $this->reader()->byCorrelationId($this->correlationId(), 5000));
    }

    public function test_administrative_history_is_filtered_paginated_and_excludes_sensitive_columns(): void
    {
        $matched = $this->insertAuditLog([
            'event_type' => 'usermanagement.admin.profile_phone_number.deleted',
            'subject_type' => 'profile_phone_number',
            'subject_id' => '77',
            'occurred_at' => '2026-11-14 12:00:00',
            'metadata' => json_encode(['profile_id' => 42, 'outcome' => 'success']),
        ]);
        $this->insertAuditLog([
            'event_type' => 'usermanagement.admin.profile_phone_number.deleted',
            'subject_type' => 'profile_phone_number',
            'subject_id' => '78',
            'occurred_at' => '2026-11-14 12:00:00',
        ]);
        $this->insertAuditLog([
            'event_type' => 'system.audit.recorded',
            'subject_type' => 'profile_phone_number',
            'subject_id' => '77',
            'occurred_at' => '2026-11-14 12:00:00',
        ]);

        $page = $this->reader()->administrativeHistory(new AuditHistoryQuery(
            from: new \DateTimeImmutable('2026-11-14 11:00:00 UTC'),
            to: new \DateTimeImmutable('2026-11-14 13:00:00 UTC'),
            eventType: 'usermanagement.admin.profile_phone_number.deleted',
            resourceType: 'profile_phone_number',
            resourceId: '77',
            page: 1,
            perPage: 1,
        ));

        $this->assertSame(1, $page->total());
        $this->assertSame([$matched], $page->getCollection()->pluck('id')->all());
        $this->assertArrayHasKey('metadata', $page->items()[0]->getAttributes());
        $this->assertArrayNotHasKey('ip_address', $page->items()[0]->getAttributes());
        $this->assertArrayNotHasKey('user_agent', $page->items()[0]->getAttributes());
    }

    public function test_a_zero_or_negative_limit_is_clamped_to_one(): void
    {
        $this->insertMany(3);
        $this->insertAuditLog([
            'correlation_id' => (string) Str::uuid7(),
            'subject_type' => 'patient',
            'subject_id' => '1',
            'actor_type' => 'user',
            'actor_id' => 1,
        ]);

        $this->assertCount(1, $this->reader()->byCorrelationId($this->correlationId(), 0));
        $this->assertCount(1, $this->reader()->byCorrelationId($this->correlationId(), -10));
        $this->assertCount(1, $this->reader()->forSubject('patient', 1, 0));
        $this->assertCount(1, $this->reader()->forActor('user', 1, -1));
    }

    public function test_an_unknown_correlation_id_returns_an_empty_collection(): void
    {
        $rows = $this->reader()->byCorrelationId((string) Str::uuid7());

        $this->assertInstanceOf(Collection::class, $rows);
        $this->assertCount(0, $rows);
    }

    public function test_it_returns_models_that_cannot_be_updated_or_deleted(): void
    {
        $this->insertAuditLog([
            'correlation_id' => $this->correlationId(),
        ]);

        $log = $this->reader()->byCorrelationId($this->correlationId())->firstOrFail();

        try {
            $log->update(['actor_type' => 'guest']);
            $this->fail('Expected a model update to be rejected.');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        }

        try {
            $log->delete();
            $this->fail('Expected a model delete to be rejected.');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_the_reader_exposes_no_query_builder(): void
    {
        $methods = get_class_methods(AuditReader::class);

        sort($methods);

        $this->assertSame(
            ['administrativeHistory', 'byCorrelationId', 'forActor', 'forSubject'],
            $methods,
        );
    }

    public function test_no_audit_retrieval_route_is_registered(): void
    {
        $routes = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route): bool => str_contains($route->uri(), 'audit'));

        $this->assertCount(1, $routes);
        $this->assertSame('admin/audit-history', $routes->first()->uri());
    }

    private function reader(): AuditReader
    {
        return app(AuditReader::class);
    }

    private function correlationId(): string
    {
        return '0192f0a0-0000-7000-8000-000000000099';
    }

    private function insertMany(int $count): void
    {
        $correlationId = $this->correlationId();

        for ($i = 0; $i < $count; $i++) {
            $this->insertAuditLog([
                'correlation_id' => $correlationId,
                'occurred_at' => '2026-11-14 12:00:00',
            ]);
        }
    }
}
