<?php

namespace App\Modules\Audit\Listeners;

use App\Modules\AccessControl\Events\AccessControlChanged;
use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditCategory;
use App\Modules\Audit\Data\AuditEvent;
use Illuminate\Support\Carbon;

final class RecordAccessControlChange
{
    public function __construct(private readonly AuditRecorder $recorder) {}

    public function handle(AccessControlChanged $change): void
    {
        $this->recorder->record(new AuditEvent(
            eventType: 'accesscontrol.'.$change->action,
            category: AuditCategory::Security,
            actorType: $change->actorAccountId === null ? AuditEvent::ACTOR_SYSTEM : AuditEvent::ACTOR_USER,
            actorId: $change->actorAccountId,
            subjectType: $change->subjectType,
            subjectId: $change->subjectId,
            occurredAt: Carbon::now('UTC')->toDateTimeImmutable(),
            metadata: array_filter([
                'component' => 'access_control',
                'reason_code' => $change->detail,
                'outcome' => $change->action,
            ], static fn (mixed $value): bool => $value !== null),
        ));
    }
}
