<?php

namespace Tests\Feature\Integration;

use App\Modules\Audit\Contracts\AuditReader;
use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditCategory;
use App\Modules\Audit\Data\AuditEvent;
use App\Modules\Audit\Services\FailOpenAuditRecorder;
use App\Modules\Notifications\Contracts\AuthenticationEmailDispatcher;
use App\Modules\Notifications\Data\AuthenticationEmailMessage;
use App\Modules\Notifications\Data\AuthenticationEmailType;
use App\Modules\Notifications\Jobs\SendAuthenticationEmail;
use App\Support\Observability\CorrelationContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\InteractsWithOperationsLog;
use Tests\TestCase;

class AuditCorrelationIntegrationTest extends TestCase
{
    use InteractsWithOperationsLog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://app.example.test']);

        $this->useTemporaryOperationsLog();
    }

    protected function tearDown(): void
    {
        $this->deleteOperationsLog();

        parent::tearDown();
    }

    public function test_the_http_correlation_id_flows_into_audit_and_a_queued_email_job(): void
    {
        Queue::fake();

        Route::get('/__sp01/correlation', function (
            CorrelationContext $context,
            AuditRecorder $recorder,
            AuthenticationEmailDispatcher $dispatcher,
        ) {
            $correlationId = $context->id();

            $recorder->record($this->auditEvent());

            $dispatcher->send(new AuthenticationEmailMessage(
                type: AuthenticationEmailType::Verification,
                recipient: 'person@example.test',
                actionUrl: 'https://app.example.test/verify-email?token=abc123',
                expiresAt: new DateTimeImmutable('+1 hour', new DateTimeZone('UTC')),
                correlationId: $correlationId,
            ));

            return response()->noContent();
        });

        $response = $this->get('/__sp01/correlation', [
            'X-Correlation-ID' => 'client-supplied-correlation-id',
        ]);

        $response->assertNoContent();

        $correlationId = (string) $response->headers->get('X-Correlation-ID');

        $this->assertTrue(Str::isUuid($correlationId));
        $this->assertNotSame('client-supplied-correlation-id', $correlationId);

        $row = DB::table('audit_logs')->first();
        $this->assertNotNull($row);
        $this->assertSame($correlationId, $row->correlation_id);

        Queue::assertPushed(SendAuthenticationEmail::class, function (SendAuthenticationEmail $job) use ($correlationId): bool {
            return $job->message->correlationId === $correlationId;
        });
    }

    public function test_an_audit_failure_does_not_break_the_primary_operation(): void
    {
        $this->app->instance(
            AuditRecorder::class,
            new FailOpenAuditRecorder(new class implements AuditRecorder
            {
                public function record(AuditEvent $event): void
                {
                    throw new RuntimeException('audit storage unavailable');
                }
            }),
        );

        Route::get('/__sp01/primary-operation', function (AuditRecorder $recorder) {
            $recorder->record($this->auditEvent());

            return response('primary-operation-completed', 200);
        });

        $response = $this->get('/__sp01/primary-operation');

        $response->assertOk();
        $this->assertSame('primary-operation-completed', $response->getContent());

        $log = $this->operationsLogContents();

        $this->assertStringContainsString('audit.persist.failed', $log);
        $this->assertStringContainsString('identity.verification_requested', $log);
        $this->assertStringNotContainsString('audit storage unavailable', $log);
    }

    public function test_the_same_correlation_id_can_read_back_the_audit_row(): void
    {
        Route::get('/__sp01/read-back', function (AuditRecorder $recorder, CorrelationContext $context) {
            $correlationId = $context->id();

            $recorder->record($this->auditEvent());

            return response()->json([
                'correlation_id' => $correlationId,
                'rows' => app(AuditReader::class)
                    ->byCorrelationId($correlationId)
                    ->count(),
            ]);
        });

        $response = $this->get('/__sp01/read-back');

        $response->assertOk();
        $payload = $response->json();

        $this->assertSame(1, $payload['rows']);
        $this->assertSame($payload['correlation_id'], (string) $response->headers->get('X-Correlation-ID'));
    }

    public function test_the_context_is_cleared_after_the_request(): void
    {
        Route::get('/__sp01/context', fn (CorrelationContext $context) => response()->json([
            'has_context' => $context->current() !== null,
        ]));

        $this->get('/__sp01/context')->assertOk()->assertJson(['has_context' => true]);

        $this->assertNull(app(CorrelationContext::class)->current());
    }

    private function auditEvent(): AuditEvent
    {
        return new AuditEvent(
            eventType: 'identity.verification_requested',
            category: AuditCategory::Security,
            actorType: AuditEvent::ACTOR_GUEST,
            actorId: null,
            subjectType: null,
            subjectId: null,
            occurredAt: new DateTimeImmutable('2026-11-15 10:00:00', new DateTimeZone('UTC')),
            metadata: ['template' => 'verification'],
        );
    }
}
