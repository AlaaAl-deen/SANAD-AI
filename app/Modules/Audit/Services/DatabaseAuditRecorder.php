<?php

namespace App\Modules\Audit\Services;

use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditCategory;
use App\Modules\Audit\Data\AuditEvent;
use App\Support\Observability\CorrelationContext;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * Persists audit events through a direct query-builder insert.
 *
 * The query builder is used deliberately: AuditLog model guards must not be
 * bypassed, and no model event may fire from a persistence path.
 */
class DatabaseAuditRecorder implements AuditRecorder
{
    public function __construct(
        private readonly MetadataSanitizer $sanitizer,
        private readonly CorrelationContext $correlation,
    ) {}

    /**
     * @throws JsonException
     */
    public function record(AuditEvent $event): void
    {
        $occurredAt = $event->occurredAt;
        $metadata = $this->sanitizer->sanitize($event->metadata);

        $retainUntil = $event->category === AuditCategory::Security
            ? $occurredAt->modify('+'.(int) config('audit.retention.security_days', 60).' days')
            : null;

        DB::table('audit_logs')->insert([
            'event_type' => $event->eventType,
            'category' => $event->category->value,
            'actor_type' => $event->actorType,
            'actor_id' => $event->actorId,
            'subject_type' => $event->subjectType,
            'subject_id' => $event->subjectId,
            'attempted_identity_hmac' => $event->attemptedIdentityHmac,
            'correlation_id' => $event->correlationId ?? $this->correlation->id(),
            'ip_address' => $event->ipAddress,
            'user_agent' => $event->userAgent,
            'metadata' => $metadata === [] ? null : json_encode($metadata, JSON_THROW_ON_ERROR),
            'occurred_at' => $occurredAt->format('Y-m-d H:i:s'),
            'retain_until' => $retainUntil?->format('Y-m-d H:i:s'),
        ]);
    }
}
