<?php

namespace App\Modules\CareNetwork\Application;

use App\Modules\CareNetwork\Contracts\AuthorizedRepresentativeCheckContract;
use App\Modules\CareNetwork\Contracts\PendingPairRequestCoordinatorContract;
use App\Modules\CareNetwork\Domain\CareRelationshipStatus;
use App\Modules\CareNetwork\Domain\InvitationStatus;
use App\Modules\CareNetwork\Domain\PendingConnectionConflict;
use App\Modules\CareNetwork\Domain\PendingConnectionConflictReason;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\CareNetwork\Domain\RequestDirection;
use App\Modules\CareNetwork\Events\CareInvitationCreated;
use App\Modules\CareNetwork\Events\CareInvitationResponded;
use App\Modules\CareNetwork\Models\CareConnectionPair;
use App\Modules\CareNetwork\Models\CareInvitation;
use App\Modules\CareNetwork\Models\CareRelationship;
use App\Modules\CareNetwork\Models\CareRelationshipPermission;
use App\Modules\Identity\Contracts\AccountDirectoryContract;
use App\Modules\UserManagement\Contracts\PatientAuthorizationProfileContract;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

final class CaregiverRequestManager
{
    private const GENERIC_LOOKUP_ERROR = 'تعذر التحقق من بيانات المريض. راجع البريد الإلكتروني وحاول مرة أخرى.';

    public function __construct(
        private readonly AuthorizedRepresentativeCheckContract $representatives,
        private readonly PendingPairRequestCoordinatorContract $pairs,
        private readonly AccountDirectoryContract $accounts,
        private readonly PatientAuthorizationProfileContract $profiles,
    ) {}

    public function create(int $caregiverId, string $patientEmail): CareInvitation
    {
        $this->requireEligibleCaregiver($caregiverId);

        $patientId = $this->accounts->findActiveAccountIdByEmail($patientEmail);
        $patient = $patientId === null ? null : $this->profiles->eligiblePatientSummaryForAccount($patientId);
        if ($patient === null || $patientId === $caregiverId) {
            throw ValidationException::withMessages(['patient_email' => self::GENERIC_LOOKUP_ERROR]);
        }

        $expiresAt = Carbon::now('UTC')->addDays(7);

        $request = DB::transaction(function () use ($caregiverId, $patientId, $patient, $expiresAt): CareInvitation {
            $statuses = $this->accounts->lockAccountStatuses([$caregiverId, $patientId]);
            if (($statuses[$caregiverId] ?? null) !== 'active') {
                throw new AuthorizationException('An active Caregiver account is required.');
            }
            if (($statuses[$patientId] ?? null) !== 'active') {
                throw ValidationException::withMessages(['patient_email' => self::GENERIC_LOOKUP_ERROR]);
            }
            if ($this->profiles->eligibleCaregiverSummary($caregiverId) === null
                || $this->profiles->eligiblePatientSummaryForAccount($patientId) === null) {
                throw ValidationException::withMessages(['patient_email' => self::GENERIC_LOOKUP_ERROR]);
            }

            $pair = $this->pairs->lockPair($patient->patientProfileId, $caregiverId);
            if ($this->pairs->hasPendingRequest($pair)) {
                throw new PendingConnectionConflict(PendingConnectionConflictReason::PendingRequest);
            }
            if (CareRelationship::query()->where('patient_profile_id', $patient->patientProfileId)
                ->where('caregiver_user_id', $caregiverId)
                ->where('status', CareRelationshipStatus::Active->value)->exists()) {
                throw new PendingConnectionConflict(PendingConnectionConflictReason::ExistingRelationship);
            }

            $request = CareInvitation::query()->create([
                'patient_profile_id' => $patient->patientProfileId,
                'inviter_user_id' => $caregiverId,
                'invitee_user_id' => $patientId,
                'request_direction' => RequestDirection::CaregiverRequest->value,
                'status' => InvitationStatus::Pending->value,
                'expires_at' => $expiresAt,
            ]);

            $this->pairs->claim($pair, RequestDirection::CaregiverRequest->value, (int) $request->getKey(), $expiresAt);
            $representativeId = $this->profiles->currentAuthorizedRepresentativeAccountId($patient->patientProfileId);
            Event::dispatch(new CareInvitationCreated(
                (int) $request->getKey(),
                $representativeId ?? $patientId,
                RequestDirection::CaregiverRequest->value,
                $caregiverId,
                $patient->patientProfileId,
                $caregiverId,
            ));

            return $request;
        });

        return $request;
    }

    public function assertCanRequest(int $caregiverId): void
    {
        $this->requireEligibleCaregiver($caregiverId);
    }

    /** @return list<array{request: CareInvitation, caregiver_name: string, caregiver_email: string}> */
    public function incoming(int $actorId): array
    {
        $this->requireCurrentActiveActor($actorId);
        $patients = array_filter($this->profiles->patientSummariesForAccount($actorId), fn ($patient): bool => $patient->accountOwnerId === $actorId || $this->isRepresentative($actorId, $patient->patientProfileId));
        $patientIds = array_values(array_unique(array_merge(
            array_map(static fn ($patient): int => $patient->patientProfileId, $patients),
            $this->profiles->patientProfileIdsForRepresentative($actorId),
        )));
        $this->expireDue();

        if ($patientIds === []) {
            return [];
        }

        return CareInvitation::query()
            ->where('request_direction', RequestDirection::CaregiverRequest->value)
            ->whereIn('patient_profile_id', $patientIds)
            ->latest('id')->get()
            ->map(function (CareInvitation $request): array {
                return [
                    'request' => $request,
                    'caregiver_name' => $this->profiles->caregiverDisplayName((int) $request->inviter_user_id) ?? 'مقدم رعاية',
                    'caregiver_email' => $this->accounts->registeredEmailForAccount((int) $request->inviter_user_id) ?? '',
                ];
            })->all();
    }

    public function respond(int $actorId, int $requestId, bool $accept): CareInvitation
    {
        $initial = $this->requestForDirection($requestId);
        $this->requirePatientAuthority($actorId, (int) $initial->patient_profile_id);
        $patient = $this->profiles->patientSummary((int) $initial->patient_profile_id);
        if ($patient === null || $patient->accountOwnerId === null) {
            throw new ModelNotFoundException;
        }

        $relationshipId = null;
        DB::transaction(function () use ($actorId, $requestId, $initial, $patient, $accept, &$relationshipId): void {
            $statuses = $this->accounts->lockAccountStatuses([$actorId, (int) $patient->accountOwnerId, (int) $initial->inviter_user_id]);
            if (($statuses[$actorId] ?? null) !== 'active') {
                throw new AuthorizationException('An active account is required.');
            }
            if ($accept && (($statuses[(int) $patient->accountOwnerId] ?? null) !== 'active'
                || ($statuses[(int) $initial->inviter_user_id] ?? null) !== 'active')) {
                throw new AuthorizationException('Both accounts must be active to accept this request.');
            }
            if ($accept && ($this->profiles->eligibleCaregiverSummary((int) $initial->inviter_user_id) === null
                || $this->profiles->eligiblePatientSummaryForAccount((int) $patient->accountOwnerId)?->patientProfileId !== (int) $initial->patient_profile_id)) {
                throw new AuthorizationException('Both profiles must remain eligible to accept this request.');
            }
            $this->requirePatientAuthority($actorId, (int) $initial->patient_profile_id);
            $pair = $this->pairs->lockPair((int) $initial->patient_profile_id, (int) $initial->inviter_user_id);
            $request = $this->requestForDirection($requestId, true);
            $this->requirePending($request);
            $now = Carbon::now('UTC');
            if ($request->expires_at->gt($now)) {
                $this->requirePairReservation($pair, $requestId);
            }
            if ($request->expires_at->lte($now)) {
                $this->finishRequest($request, $pair, InvitationStatus::Expired, $actorId, $now);

                return;
            }

            if ($accept) {
                if (CareRelationship::query()->where('patient_profile_id', $request->patient_profile_id)
                    ->where('caregiver_user_id', $request->inviter_user_id)
                    ->where('status', CareRelationshipStatus::Active->value)->exists()) {
                    throw new PendingConnectionConflict(PendingConnectionConflictReason::ExistingRelationship);
                }
                $relationshipId = $this->createRelationship($request, $now);
                $status = InvitationStatus::Accepted;
            } else {
                $status = InvitationStatus::Rejected;
            }
            $this->finishRequest($request, $pair, $status, $actorId, $now, $relationshipId);
        });

        $request = CareInvitation::query()->findOrFail($requestId);

        return $request;
    }

    public function cancelByPatientEmail(int $caregiverId, string $patientEmail): void
    {
        $this->requireEligibleCaregiver($caregiverId);
        $patientId = $this->accounts->findActiveAccountIdByEmail($patientEmail);
        if ($patientId === null || $patientId === $caregiverId) {
            return;
        }

        DB::transaction(function () use ($caregiverId, $patientId): void {
            $statuses = $this->accounts->lockAccountStatuses([$caregiverId, $patientId]);
            if (($statuses[$caregiverId] ?? null) !== 'active'
                || $this->profiles->eligibleCaregiverSummary($caregiverId) === null) {
                throw new AuthorizationException('An active, completed Caregiver Profile is required.');
            }

            $request = CareInvitation::query()->where('request_direction', RequestDirection::CaregiverRequest->value)
                ->where('inviter_user_id', $caregiverId)->where('invitee_user_id', $patientId)
                ->where('status', InvitationStatus::Pending->value)->orderByDesc('id')->lockForUpdate()->first();
            if ($request === null) {
                return;
            }

            $pair = $this->pairs->lockPair((int) $request->patient_profile_id, $caregiverId);
            $now = Carbon::now('UTC');
            if ($request->expires_at->gt($now)) {
                $this->requirePairReservation($pair, (int) $request->getKey());
            }
            $status = $request->expires_at->lte($now) ? InvitationStatus::Expired : InvitationStatus::Cancelled;
            $this->finishRequest($request, $pair, $status, $caregiverId, $now);
        });
    }

    public function expireDue(): int
    {
        $count = 0;
        CareInvitation::query()->where('request_direction', RequestDirection::CaregiverRequest->value)
            ->where('status', InvitationStatus::Pending->value)->where('expires_at', '<=', Carbon::now('UTC'))
            ->orderBy('id')->chunkById(100, function ($requests) use (&$count): void {
                foreach ($requests as $initial) {
                    $expired = DB::transaction(function () use ($initial): bool {
                        $pair = $this->pairs->lockPair((int) $initial->patient_profile_id, (int) $initial->inviter_user_id);
                        $request = $this->requestForDirection((int) $initial->getKey(), true);
                        if ($request->status !== InvitationStatus::Pending->value || $request->expires_at->gt(Carbon::now('UTC'))) {
                            return false;
                        }
                        $this->finishRequest($request, $pair, InvitationStatus::Expired, null, Carbon::now('UTC'));

                        return true;
                    });
                    $count += $expired ? 1 : 0;
                }
            });

        return $count;
    }

    private function createRelationship(CareInvitation $request, Carbon $now): int
    {
        $relationship = CareRelationship::query()->create([
            'patient_profile_id' => $request->patient_profile_id,
            'caregiver_user_id' => $request->inviter_user_id,
            'status' => 'ACTIVE',
            'activated_at' => $now,
            'source_invitation_id' => $request->getKey(),
        ]);
        foreach (PermissionGroup::caregiverRequestBasicSet() as $group) {
            CareRelationshipPermission::query()->create([
                'care_relationship_id' => $relationship->getKey(),
                'permission_group' => $group,
            ]);
        }

        return (int) $relationship->getKey();
    }

    private function finishRequest(CareInvitation $request, CareConnectionPair $pair, InvitationStatus $status, ?int $actorId, Carbon $now, ?int $relationshipId = null): void
    {
        $request->forceFill([
            'status' => $status->value,
            'responded_at' => $now,
            'responded_by_user_id' => $actorId,
        ])->save();
        $this->pairs->release($pair, RequestDirection::CaregiverRequest->value, (int) $request->getKey());
        Event::dispatch(new CareInvitationResponded(
            (int) $request->getKey(),
            (int) $request->inviter_user_id,
            RequestDirection::CaregiverRequest->value,
            $status->value,
            $actorId,
            (int) $request->patient_profile_id,
            (int) $request->inviter_user_id,
            $relationshipId,
            $status === InvitationStatus::Accepted ? PermissionGroup::caregiverRequestBasicSet() : [],
        ));
    }

    private function requestForDirection(int $requestId, bool $lock = false): CareInvitation
    {
        $query = CareInvitation::query()->whereKey($requestId)
            ->where('request_direction', RequestDirection::CaregiverRequest->value);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    private function requirePatientAuthority(int $actorId, int $patientProfileId): void
    {
        $this->requireCurrentActiveActor($actorId);
        $patient = $this->profiles->patientSummary($patientProfileId);
        $actor = Auth::user();
        if ($patient === null || ($patient->accountOwnerId !== $actorId
            && (! $actor instanceof Authenticatable
                || ! $this->representatives->allows($actor, $patientProfileId)))) {
            throw new ModelNotFoundException;
        }
    }

    private function isRepresentative(int $actorId, int $patientProfileId): bool
    {
        $actor = Auth::user();

        return $actor instanceof Authenticatable
            && (int) $actor->getAuthIdentifier() === $actorId
            && $this->representatives->allows($actor, $patientProfileId);
    }

    private function requireEligibleCaregiver(int $caregiverId): void
    {
        $this->requireCurrentActiveActor($caregiverId);
        if ($this->profiles->eligibleCaregiverSummary($caregiverId) === null) {
            throw new AuthorizationException('A completed Caregiver Profile is required.');
        }
    }

    private function requireCurrentActiveActor(int $actorId): void
    {
        $actor = Auth::user();
        if (! $actor instanceof Model
            || ! $actor->exists
            || (int) $actor->getAuthIdentifier() !== $actorId
            || ! $this->accounts->isActiveAccountId($actorId)) {
            throw new AuthorizationException('An active authenticated account is required.');
        }
    }

    private function requirePending(CareInvitation $request): void
    {
        if ($request->status !== InvitationStatus::Pending->value) {
            throw ValidationException::withMessages(['request' => 'لم يعد الطلب معلقًا.']);
        }
    }

    private function requirePairReservation(CareConnectionPair $pair, int $requestId): void
    {
        if ($pair->pending_request_direction !== RequestDirection::CaregiverRequest->value
            || (int) $pair->pending_request_id !== $requestId) {
            throw ValidationException::withMessages(['request' => 'لم يعد هذا الطلب يملك حجز الارتباط.']);
        }
    }
}
