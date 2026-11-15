<?php

namespace App\Modules\Identity\Services;

use App\Modules\Audit\Contracts\AttemptedIdentityHasher;
use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditCategory;
use App\Modules\Audit\Data\AuditEvent;
use App\Support\Observability\CorrelationContext;
use Illuminate\Http\Request;

class IdentityAudit
{
    public function __construct(
        private readonly AuditRecorder $recorder,
        private readonly AttemptedIdentityHasher $hasher,
        private readonly CorrelationContext $correlation,
        private readonly Request $request,
    ) {}

    public function record(string $event, ?int $userId = null, ?string $attemptedIdentity = null): void
    {
        $this->recorder->record(new AuditEvent(
            eventType: 'identity.'.$event,
            category: AuditCategory::Security,
            actorType: $userId === null ? AuditEvent::ACTOR_GUEST : AuditEvent::ACTOR_USER,
            actorId: $userId,
            subjectType: $userId === null ? null : 'user',
            subjectId: $userId,
            occurredAt: now('UTC')->toDateTimeImmutable(),
            ipAddress: $this->request->ip(),
            userAgent: $this->request->userAgent(),
            metadata: ['component' => 'identity', 'auth_method' => 'web'],
            correlationId: $this->correlation->id(),
            attemptedIdentityHmac: $attemptedIdentity === null ? null : $this->hasher->hash($attemptedIdentity),
        ));
    }
}
