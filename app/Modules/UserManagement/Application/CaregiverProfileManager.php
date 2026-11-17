<?php

namespace App\Modules\UserManagement\Application;

use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditCategory;
use App\Modules\Audit\Data\AuditEvent;
use App\Modules\UserManagement\Contracts\CaregiverProfileAvailabilityContract;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\CaregiverProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class CaregiverProfileManager implements CaregiverProfileAvailabilityContract
{
    public function __construct(
        private readonly InitialRoleSelectionContract $roleSelections,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * @return array{profile: CaregiverProfile, created: bool}
     */
    public function createForOwner(int $userId): array
    {
        try {
            [$profile, $created] = DB::transaction(function () use ($userId): array {
                $personalProfile = PersonalProfile::query()
                    ->where('user_id', $userId)
                    ->lockForUpdate()
                    ->first();

                if ($personalProfile === null || $personalProfile->profile_completion_status !== 'complete') {
                    throw new AuthorizationException('A complete Personal Profile is required for this operation.');
                }

                if (! $this->roleSelections->isEligibleForRoleProfile((int) $personalProfile->getKey(), 'caregiver')) {
                    throw new AuthorizationException('The selected role does not permit this Caregiver Profile operation.');
                }

                $existing = CaregiverProfile::query()
                    ->where('personal_profile_id', $personalProfile->getKey())
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    return [$existing, false];
                }

                $profile = CaregiverProfile::query()->create([
                    'personal_profile_id' => $personalProfile->getKey(),
                ]);

                return [$profile, true];
            });
        } catch (QueryException $exception) {
            if (! $this->isPersonalProfileDuplicate($exception)) {
                throw $exception;
            }

            $personalProfile = PersonalProfile::query()
                ->where('user_id', $userId)
                ->firstOrFail();
            $profile = CaregiverProfile::query()
                ->where('personal_profile_id', $personalProfile->getKey())
                ->firstOrFail();
            $created = false;
        }

        if ($created) {
            $this->recordCreationAudit($userId, (int) $profile->getKey());
        }

        return ['profile' => $profile->load('personalProfile'), 'created' => $created];
    }

    public function findForOwner(int $userId): ?CaregiverProfile
    {
        return CaregiverProfile::query()
            ->whereHas('personalProfile', static fn ($query) => $query->where('user_id', $userId))
            ->with('personalProfile')
            ->first();
    }

    public function existsForPersonalProfile(int $personalProfileId): bool
    {
        if (! Schema::hasTable('caregiver_profiles')) {
            return false;
        }

        return CaregiverProfile::query()
            ->where('personal_profile_id', $personalProfileId)
            ->exists();
    }

    private function isPersonalProfileDuplicate(QueryException $exception): bool
    {
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        $message = (string) ($exception->errorInfo[2] ?? $exception->getMessage());

        return match (DB::connection()->getDriverName()) {
            'mysql' => $driverCode === 1062 && str_contains($message, 'caregiver_profiles_personal_profile_id_unique'),
            'sqlite' => $driverCode === 19 && preg_match('/UNIQUE constraint failed:\s*caregiver_profiles\.personal_profile_id/i', $message) === 1,
            default => false,
        };
    }

    private function recordCreationAudit(int $userId, int $caregiverProfileId): void
    {
        try {
            $this->audit->record(new AuditEvent(
                eventType: 'usermanagement.caregiver_profile.created',
                category: AuditCategory::General,
                actorType: AuditEvent::ACTOR_USER,
                actorId: $userId,
                subjectType: 'caregiver_profile',
                subjectId: $caregiverProfileId,
                occurredAt: Carbon::now('UTC')->toDateTimeImmutable(),
            ));
        } catch (Throwable $exception) {
            try {
                Log::channel(config('audit.operations_channel', 'operations'))->error('usermanagement.caregiver_profile_audit_failed', [
                    'actor_id' => $userId,
                    'caregiver_profile_id' => $caregiverProfileId,
                    'exception_class' => $exception::class,
                ]);
            } catch (Throwable) {
                // Audit and diagnostics failures must not reverse a committed profile.
            }
        }
    }
}
