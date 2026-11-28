<?php

namespace App\Modules\UserManagement\Listeners;

use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditCategory;
use App\Modules\Audit\Data\AuditEvent;
use App\Modules\UserManagement\Events\PatientProfileCreatedOnBehalf;
use App\Modules\UserManagement\Models\AuthorizedRepresentativeAssignment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class AssignAuthorizedRepresentative
{
    public function __construct(private readonly AuditRecorder $audit) {}

    public function handle(PatientProfileCreatedOnBehalf $event): void
    {
        if ($event->patientProfileId < 1 || $event->creatorUserId < 1) {
            throw new InvalidArgumentException('The patient profile and representative account IDs must be positive.');
        }

        $existing = AuthorizedRepresentativeAssignment::query()
            ->where('patient_profile_id', $event->patientProfileId)
            ->first();
        if ($existing !== null) {
            if ((int) $existing->representative_user_id === $event->creatorUserId) {
                return;
            }

            throw new LogicException('A patient profile already has a different Authorized Representative.');
        }

        $assignedAt = Carbon::now('UTC');
        $assignment = AuthorizedRepresentativeAssignment::query()->create([
            'patient_profile_id' => $event->patientProfileId,
            'representative_user_id' => $event->creatorUserId,
            'assigned_by_user_id' => $event->creatorUserId,
            'assigned_at' => $assignedAt,
        ]);

        DB::afterCommit(function () use ($event, $assignment, $assignedAt): void {
            $this->audit->record(new AuditEvent(
                eventType: 'usermanagement.authorized_representative.assigned',
                category: AuditCategory::General,
                actorType: AuditEvent::ACTOR_USER,
                actorId: $event->creatorUserId,
                subjectType: 'authorized_representative_assignment',
                subjectId: (int) $assignment->getKey(),
                occurredAt: $assignedAt->toDateTimeImmutable(),
                metadata: ['profile_id' => $event->patientProfileId, 'outcome' => 'assigned'],
            ));
        });
    }
}
