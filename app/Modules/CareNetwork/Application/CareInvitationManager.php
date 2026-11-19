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
use App\Modules\CareNetwork\Models\CareInvitation;
use App\Modules\CareNetwork\Models\CareInvitationPermission;
use App\Modules\CareNetwork\Models\CareRelationship;
use App\Modules\CareNetwork\Models\CareRelationshipPermission;
use App\Modules\Identity\Contracts\AccountDirectoryContract;
use App\Modules\UserManagement\Contracts\CareNetworkProfileContract;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class CareInvitationManager
{
    public function __construct(
        private readonly AuthorizedRepresentativeCheckContract $representatives,
        private readonly PendingPairRequestCoordinatorContract $pairs,
        private readonly AccountDirectoryContract $accounts,
        private readonly CareNetworkProfileContract $profiles,
    ) {}

    /** @param list<string> $permissionGroups @return array{patient: object, caregiver: object, permission_groups: list<string>} */
    public function prepare(int $actorId, int $patientProfileId, string $email, array $permissionGroups): array
    {
        $groups = $this->validatedPermissionGroups($permissionGroups);
        $patient = $this->authorizedPatient($actorId, $patientProfileId);
        $inviteeId = $this->accounts->findActiveAccountIdByEmail($email);
        $caregiver = $inviteeId === null ? null : $this->profiles->eligibleCaregiverSummary($inviteeId);

        if ($caregiver === null) {
            throw ValidationException::withMessages([
                'invitee_email' => 'لم يتم العثور على مقدم رعاية مسجل ونشط ومؤهل بهذا البريد الإلكتروني.',
            ]);
        }

        return ['patient' => $patient, 'caregiver' => $caregiver, 'permission_groups' => $groups];
    }

    /** @param list<string> $permissionGroups */
    public function create(int $actorId, int $patientProfileId, string $email, array $permissionGroups): CareInvitation
    {
        $draft = $this->prepare($actorId, $patientProfileId, $email, $permissionGroups);
        $caregiverId = $draft['caregiver']->userId;
        $expiresAt = Carbon::now('UTC')->addDays(7);

        $invitation = DB::transaction(function () use ($actorId, $patientProfileId, $caregiverId, $draft, $expiresAt): CareInvitation {
            $accountStatuses = $this->accounts->lockAccountStatuses([$actorId, $caregiverId]);
            if (($accountStatuses[$actorId] ?? null) !== 'active') {
                throw new AuthorizationException('An active account is required.');
            }
            if (($accountStatuses[$caregiverId] ?? null) !== 'active') {
                throw ValidationException::withMessages([
                    'invitee_email' => 'لم يتم العثور على مقدم رعاية مسجل ونشط ومؤهل بهذا البريد الإلكتروني.',
                ]);
            }

            $this->authorizedPatient($actorId, $patientProfileId);
            if ($this->profiles->eligibleCaregiverSummary($caregiverId) === null) {
                throw ValidationException::withMessages([
                    'invitee_email' => 'لم يتم العثور على مقدم رعاية مسجل ونشط ومؤهل بهذا البريد الإلكتروني.',
                ]);
            }

            $pair = $this->pairs->lockPair($patientProfileId, $caregiverId);
            if ($this->pairs->hasPendingRequest($pair)) {
                throw new PendingConnectionConflict(PendingConnectionConflictReason::PendingRequest);
            }
            if (CareRelationship::query()
                ->where('patient_profile_id', $patientProfileId)
                ->where('caregiver_user_id', $caregiverId)
                ->where('status', CareRelationshipStatus::Active->value)
                ->exists()) {
                throw new PendingConnectionConflict(PendingConnectionConflictReason::ExistingRelationship);
            }

            $invitation = CareInvitation::query()->create([
                'patient_profile_id' => $patientProfileId,
                'inviter_user_id' => $actorId,
                'invitee_user_id' => $caregiverId,
                'request_direction' => RequestDirection::Invitation->value,
                'status' => InvitationStatus::Pending->value,
                'expires_at' => $expiresAt,
            ]);

            foreach ($draft['permission_groups'] as $group) {
                CareInvitationPermission::query()->create([
                    'care_invitation_id' => $invitation->getKey(),
                    'permission_group' => $group,
                ]);
            }

            $this->pairs->claim($pair, RequestDirection::Invitation->value, (int) $invitation->getKey(), $expiresAt);
            Event::dispatch(new CareInvitationCreated(
                (int) $invitation->getKey(),
                $caregiverId,
                RequestDirection::Invitation->value,
                $actorId,
                $patientProfileId,
                $caregiverId,
            ));

            return $invitation->load('permissionGroups');
        });

        return $invitation;
    }

    /** @return Collection<int, CareInvitation> */
    public function outgoing(int $actorId, int $patientProfileId): Collection
    {
        $this->authorizedPatient($actorId, $patientProfileId);
        $this->expireDue();

        return CareInvitation::query()
            ->where('request_direction', RequestDirection::Invitation->value)
            ->where('patient_profile_id', $patientProfileId)
            ->with('permissionGroups')
            ->latest('id')
            ->get();
    }

    public function patientForActor(int $actorId, int $patientProfileId): object
    {
        return $this->authorizedPatient($actorId, $patientProfileId);
    }

    /** @return list<object> */
    public function patientsForActor(int $actorId): array
    {
        if (! $this->authenticatedActiveActor($actorId)) {
            throw new AuthorizationException('An active account is required.');
        }

        return array_values(array_filter(
            $this->profiles->patientSummariesForAccount($actorId),
            fn ($patient): bool => $patient->accountOwnerId === $actorId
                || $this->representatives->allows(auth()->user(), $patient->patientProfileId),
        ));
    }

    public function caregiverDisplayName(int $caregiverId): ?string
    {
        return $this->profiles->caregiverDisplayName($caregiverId);
    }

    public function patientDisplayName(int $patientProfileId): string
    {
        $patient = $this->profiles->patientSummary($patientProfileId);
        if ($patient === null) {
            throw (new ModelNotFoundException)->setModel('PatientProfile', [$patientProfileId]);
        }

        return $patient->displayName;
    }

    /** @return Collection<int, CareInvitation> */
    public function incoming(int $caregiverId): Collection
    {
        if (! $this->accounts->isActiveAccountId($caregiverId)
            || $this->profiles->eligibleCaregiverSummary($caregiverId) === null) {
            throw new AuthorizationException('A completed Caregiver Profile is required.');
        }

        $this->expireDue();

        return CareInvitation::query()
            ->where('request_direction', RequestDirection::Invitation->value)
            ->where('invitee_user_id', $caregiverId)
            ->with('permissionGroups')
            ->latest('id')
            ->get();
    }

    public function respond(int $caregiverId, int $invitationId, bool $accept, ?string $reason = null): CareInvitation
    {
        if (! $accept) {
            $this->validateRejectionReason($reason);
        }

        $initial = CareInvitation::query()
            ->whereKey($invitationId)
            ->where('request_direction', RequestDirection::Invitation->value)
            ->where('invitee_user_id', $caregiverId)
            ->firstOrFail();

        $relationshipId = null;
        DB::transaction(function () use ($caregiverId, $invitationId, $accept, $reason, $initial, &$relationshipId): void {
            $accountStatuses = $this->accounts->lockAccountStatuses([$caregiverId]);
            if (($accountStatuses[$caregiverId] ?? null) !== 'active') {
                throw new AuthorizationException('An active, completed Caregiver Profile is required.');
            }

            $pair = $this->pairs->lockPair((int) $initial->patient_profile_id, $caregiverId);
            $invitation = CareInvitation::query()
                ->whereKey($invitationId)
                ->where('request_direction', RequestDirection::Invitation->value)
                ->where('invitee_user_id', $caregiverId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->requirePending($invitation);
            $now = Carbon::now('UTC');
            if ($invitation->expires_at->lte($now)) {
                $invitation->forceFill([
                    'status' => InvitationStatus::Expired->value,
                    'responded_at' => $now,
                ])->save();
                $this->pairs->release($pair, RequestDirection::Invitation->value, $invitationId);
                Event::dispatch(new CareInvitationResponded(
                    $invitationId,
                    (int) $invitation->inviter_user_id,
                    RequestDirection::Invitation->value,
                    InvitationStatus::Expired->value,
                    null,
                    (int) $invitation->patient_profile_id,
                    (int) $invitation->invitee_user_id,
                ));

                return;
            }

            if ($this->profiles->eligibleCaregiverSummary($caregiverId) === null) {
                throw new AuthorizationException('An active, completed Caregiver Profile is required.');
            }

            if ($accept) {
                $relationshipId = $this->activateRelationship($invitation, $now);
                $status = InvitationStatus::Accepted;
            } else {
                $status = InvitationStatus::Rejected;
                $invitation->rejection_reason = $reason;
            }

            $invitation->forceFill([
                'status' => $status->value,
                'responded_at' => $now,
            ])->save();
            $this->pairs->release($pair, RequestDirection::Invitation->value, $invitationId);
            Event::dispatch(new CareInvitationResponded(
                $invitationId,
                (int) $invitation->inviter_user_id,
                RequestDirection::Invitation->value,
                $status->value,
                $caregiverId,
                (int) $invitation->patient_profile_id,
                $caregiverId,
                $relationshipId,
                $accept ? $invitation->permissionGroups()->orderBy('permission_group')->pluck('permission_group')->all() : [],
            ));

        });

        $invitation = CareInvitation::query()->with('permissionGroups')->findOrFail($invitationId);

        return $invitation;
    }

    public function cancel(int $actorId, int $invitationId): CareInvitation
    {
        $initial = CareInvitation::query()
            ->whereKey($invitationId)
            ->where('request_direction', RequestDirection::Invitation->value)
            ->where('inviter_user_id', $actorId)
            ->firstOrFail();

        DB::transaction(function () use ($actorId, $invitationId, $initial): void {
            $pair = $this->pairs->lockPair((int) $initial->patient_profile_id, (int) $initial->invitee_user_id);
            $invitation = CareInvitation::query()
                ->whereKey($invitationId)
                ->where('request_direction', RequestDirection::Invitation->value)
                ->where('inviter_user_id', $actorId)
                ->lockForUpdate()
                ->firstOrFail();
            $this->requirePending($invitation);
            $now = Carbon::now('UTC');

            if ($invitation->expires_at->lte($now)) {
                $invitation->forceFill(['status' => InvitationStatus::Expired->value, 'responded_at' => $now])->save();
                $this->pairs->release($pair, RequestDirection::Invitation->value, $invitationId);
                Event::dispatch(new CareInvitationResponded(
                    $invitationId,
                    (int) $invitation->invitee_user_id,
                    RequestDirection::Invitation->value,
                    InvitationStatus::Expired->value,
                    null,
                    (int) $invitation->patient_profile_id,
                    (int) $invitation->invitee_user_id,
                ));

                return;
            }

            $invitation->forceFill(['status' => InvitationStatus::Cancelled->value, 'responded_at' => $now])->save();
            $this->pairs->release($pair, RequestDirection::Invitation->value, $invitationId);
            Event::dispatch(new CareInvitationResponded(
                $invitationId,
                (int) $invitation->inviter_user_id,
                RequestDirection::Invitation->value,
                InvitationStatus::Cancelled->value,
                $actorId,
                (int) $invitation->patient_profile_id,
                (int) $invitation->invitee_user_id,
            ));

        });

        $invitation = CareInvitation::query()->with('permissionGroups')->findOrFail($invitationId);

        return $invitation;
    }

    public function expireDue(): int
    {
        $query = CareInvitation::query()
            ->where('request_direction', RequestDirection::Invitation->value)
            ->where('status', InvitationStatus::Pending->value)
            ->where('expires_at', '<=', Carbon::now('UTC'))
            ->orderBy('id');
        $expired = 0;

        $query->chunkById(200, function ($invitations) use (&$expired): void {
            foreach ($invitations as $initial) {
                $didExpire = DB::transaction(function () use ($initial): bool {
                    $pair = $this->pairs->lockPair((int) $initial->patient_profile_id, (int) $initial->invitee_user_id);
                    $invitation = CareInvitation::query()->whereKey($initial->getKey())->lockForUpdate()->first();
                    if ($invitation === null || $invitation->status !== InvitationStatus::Pending->value
                        || $invitation->expires_at->gt(Carbon::now('UTC'))) {
                        return false;
                    }

                    $invitation->forceFill([
                        'status' => InvitationStatus::Expired->value,
                        'responded_at' => Carbon::now('UTC'),
                    ])->save();
                    $this->pairs->release($pair, RequestDirection::Invitation->value, (int) $invitation->getKey());

                    Event::dispatch(new CareInvitationResponded(
                        (int) $invitation->getKey(),
                        (int) $invitation->inviter_user_id,
                        RequestDirection::Invitation->value,
                        InvitationStatus::Expired->value,
                        null,
                        (int) $invitation->patient_profile_id,
                        (int) $invitation->invitee_user_id,
                    ));

                    return true;
                });
                $expired += $didExpire ? 1 : 0;
            }
        });

        return $expired;
    }

    private function activateRelationship(CareInvitation $invitation, Carbon $now): int
    {
        $relationship = CareRelationship::query()->create([
            'patient_profile_id' => $invitation->patient_profile_id,
            'caregiver_user_id' => $invitation->invitee_user_id,
            'status' => 'ACTIVE',
            'activated_at' => $now,
            'source_invitation_id' => $invitation->getKey(),
        ]);

        $groups = $invitation->permissionGroups()->orderBy('permission_group')->pluck('permission_group');
        if ($groups->isEmpty()) {
            throw ValidationException::withMessages(['permission_groups' => 'الدعوة لا تحتوي مجموعات صلاحيات صالحة.']);
        }

        foreach ($groups as $group) {
            CareRelationshipPermission::query()->create([
                'care_relationship_id' => $relationship->getKey(),
                'permission_group' => $group,
            ]);
        }

        return (int) $relationship->getKey();
    }

    private function authorizedPatient(int $actorId, int $patientProfileId): object
    {
        if (! $this->authenticatedActiveActor($actorId)) {
            throw new AuthorizationException('An active account is required.');
        }

        $patient = $this->profiles->patientSummary($patientProfileId);
        if ($patient === null) {
            throw (new ModelNotFoundException)->setModel('PatientProfile', [$patientProfileId]);
        }

        if ($patient->accountOwnerId !== $actorId
            && ! $this->representatives->allows(auth()->user(), $patientProfileId)) {
            throw (new ModelNotFoundException)->setModel('PatientProfile', [$patientProfileId]);
        }

        return $patient;
    }

    private function authenticatedActiveActor(int $actorId): bool
    {
        $principal = Auth::user();

        return $principal instanceof Model
            && $principal->exists
            && (string) $principal->getAuthIdentifier() === (string) $actorId
            && $this->accounts->isActiveAccountId($actorId);
    }

    private function validatedPermissionGroups(array $groups): array
    {
        $validator = Validator::make(['permission_groups' => array_values($groups)], [
            'permission_groups' => ['required', 'array', 'min:1'],
            'permission_groups.*' => ['required', 'string', 'in:'.implode(',', PermissionGroup::values()), 'distinct:strict'],
        ]);
        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $validated = array_values($validator->validated()['permission_groups']);
        sort($validated, SORT_STRING);

        return $validated;
    }

    private function validateRejectionReason(?string $reason): void
    {
        $validator = Validator::make(['reason' => $reason], ['reason' => ['nullable', 'string', 'max:500']]);
        if ($validator->fails()) {
            throw new ValidationException($validator);
        }
    }

    private function requirePending(CareInvitation $invitation): void
    {
        if ($invitation->status !== InvitationStatus::Pending->value) {
            throw ValidationException::withMessages(['invitation' => 'لم تعد هذه الدعوة معلقة.']);
        }
    }
}
