<?php

namespace App\Modules\CareNetwork\Application;

use App\Modules\CareNetwork\Contracts\AuthorizedRepresentativeCheckContract;
use App\Modules\CareNetwork\Contracts\PendingPairRequestCoordinatorContract;
use App\Modules\CareNetwork\Domain\CareRelationshipNotActive;
use App\Modules\CareNetwork\Domain\CareRelationshipStatus;
use App\Modules\CareNetwork\Events\CareRelationshipTerminated as CareRelationshipTerminatedEvent;
use App\Modules\CareNetwork\Models\CareRelationship;
use App\Modules\Identity\Contracts\ActiveAccountContract;
use App\Modules\UserManagement\Contracts\PatientAuthorizationProfileContract;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

final class CareRelationshipManager
{
    public function __construct(
        private readonly AuthorizedRepresentativeCheckContract $representatives,
        private readonly PendingPairRequestCoordinatorContract $pairs,
        private readonly ActiveAccountContract $accounts,
        private readonly PatientAuthorizationProfileContract $profiles,
    ) {}

    /** @return list<array{relationship: CareRelationship, patient_name: string, caregiver_name: string}> */
    public function visibleToActor(int $actorId): array
    {
        $actor = $this->requireCurrentActiveActor($actorId);
        $patientIds = [];
        foreach ($this->profiles->patientSummariesForAccount($actorId) as $patient) {
            if ($patient->accountOwnerId === $actorId || $this->representatives->allows($actor, $patient->patientProfileId)) {
                $patientIds[] = $patient->patientProfileId;
            }
        }
        $patientIds = array_values(array_unique(array_merge(
            $patientIds,
            $this->profiles->patientProfileIdsForRepresentative($actorId),
        )));

        return CareRelationship::query()
            ->where(static function ($query) use ($actorId, $patientIds): void {
                $query->where('caregiver_user_id', $actorId);
                if ($patientIds !== []) {
                    $query->orWhereIn('patient_profile_id', $patientIds);
                }
            })
            ->orderByDesc('id')
            ->get()
            ->map(function (CareRelationship $relationship): array {
                $patient = $this->profiles->patientSummary((int) $relationship->patient_profile_id);

                return [
                    'relationship' => $relationship,
                    'patient_name' => $patient?->displayName ?? 'ملف مريض',
                    'caregiver_name' => $this->profiles->caregiverDisplayName((int) $relationship->caregiver_user_id) ?? 'مقدم رعاية',
                ];
            })->all();
    }

    public function terminate(int $actorId, int $relationshipId): CareRelationship
    {
        $this->requireCurrentActiveActor($actorId);
        $initial = CareRelationship::query()->findOrFail($relationshipId);
        $patientSummary = $this->profiles->patientSummary((int) $initial->patient_profile_id);
        $this->assertCanTerminate($actorId, $initial);

        $terminatedAt = DB::transaction(function () use ($actorId, $relationshipId, $initial): Carbon {
            $this->pairs->lockPair((int) $initial->patient_profile_id, (int) $initial->caregiver_user_id);
            $relationship = CareRelationship::query()->whereKey($relationshipId)->lockForUpdate()->firstOrFail();
            $this->assertCanTerminate($actorId, $relationship);

            if ($relationship->status !== CareRelationshipStatus::Active->value) {
                throw new CareRelationshipNotActive;
            }

            $now = Carbon::now('UTC');
            $relationship->forceFill([
                'status' => CareRelationshipStatus::Terminated->value,
                'terminated_at' => $now,
                'terminated_by_user_id' => $actorId,
            ])->save();

            return $now;
        });

        Event::dispatch(new CareRelationshipTerminatedEvent(
            relationshipId: $relationshipId,
            patientAccountId: $patientSummary?->accountOwnerId,
            currentRepresentativeAccountId: $patientSummary?->accountOwnerId === null
                ? $this->profiles->currentAuthorizedRepresentativeAccountId((int) $initial->patient_profile_id)
                : null,
            caregiverAccountId: (int) $initial->caregiver_user_id,
            actorAccountId: $actorId,
            patientProfileId: (int) $initial->patient_profile_id,
            occurredAt: $terminatedAt->toDateTimeImmutable(),
        ));

        return $initial->fresh();
    }

    private function assertCanTerminate(int $actorId, CareRelationship $relationship): void
    {
        $patient = $this->profiles->patientSummary((int) $relationship->patient_profile_id);
        if ($patient === null) {
            throw (new ModelNotFoundException)->setModel('CareRelationship', [(int) $relationship->getKey()]);
        }

        if ($patient->accountOwnerId === $actorId || (int) $relationship->caregiver_user_id === $actorId) {
            return;
        }

        $actor = Auth::user();
        if ($actor instanceof Authenticatable && $this->representatives->allows($actor, (int) $relationship->patient_profile_id)) {
            return;
        }

        throw new AuthorizationException('You are not authorized to terminate this care relationship.');
    }

    private function requireCurrentActiveActor(int $actorId): Model
    {
        $actor = Auth::user();
        if (! $actor instanceof Model || ! $actor->exists
            || (int) $actor->getAuthIdentifier() !== $actorId
            || ! $this->accounts->isActive($actor)) {
            throw new AuthorizationException('An active authenticated account is required.');
        }

        return $actor;
    }
}
