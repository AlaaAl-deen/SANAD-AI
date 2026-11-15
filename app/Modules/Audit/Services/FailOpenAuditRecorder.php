<?php

namespace App\Modules\Audit\Services;

use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditEvent;
use App\Support\Observability\CorrelationContext;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fail-open decorator.
 *
 * An Audit persistence failure must never block the caller's primary
 * business operation (N-01). The failure is logged to the operations channel
 * with identifiers only. Logging itself is guarded so a logging failure
 * cannot recurse into another failure.
 */
class FailOpenAuditRecorder implements AuditRecorder
{
    public function __construct(private readonly AuditRecorder $inner) {}

    public function record(AuditEvent $event): void
    {
        try {
            $this->inner->record($event);
        } catch (Throwable $exception) {
            $this->reportFailure($event, $exception);
        }
    }

    private function reportFailure(AuditEvent $event, Throwable $exception): void
    {
        try {
            $code = $exception->getCode();

            Log::channel(config('audit.operations_channel', 'operations'))->error('audit.persist.failed', [
                'correlation_id' => $event->correlationId
                    ?? app(CorrelationContext::class)->current(),
                'event_type' => $event->eventType,
                'category' => $event->category->value,
                'actor_type' => $event->actorType,
                'exception_class' => $exception::class,
                'error_code' => $code === 0 || $code === '' ? null : $code,
            ]);
        } catch (Throwable) {
            // A logging failure must not rethrow or create a recursive failure.
        }
    }
}
