<?php

namespace App\Modules\UserManagement\Application;

use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditCategory;
use App\Modules\Audit\Data\AuditEvent;
use App\Modules\UserManagement\Contracts\CaregiverProfileAvailabilityContract;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Contracts\PatientAuthorizationProfileContract;
use App\Modules\UserManagement\Events\PatientProfileCreatedOnBehalf;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class PatientProfileManager
{
    public function __construct(
        private readonly PatientNumberAllocator $numbers,
        private readonly InitialRoleSelectionContract $roleSelections,
        private readonly CaregiverProfileAvailabilityContract $caregiverProfiles,
        private readonly PatientAuthorizationProfileContract $authorizationProfiles,
        private readonly AuditRecorder $audit,
    ) {}

    public function createForSelf(int $userId): array
    {
        $personalProfileId = DB::transaction(function () use ($userId): int {
            return (int) $this->eligibleAccountProfile($userId, 'patient')->getKey();
        });

        $existing = PatientProfile::query()->where('personal_profile_id', $personalProfileId)->first();
        if ($existing !== null) {
            $this->assertCanManagePatientProfile($existing, $userId);

            return ['profile' => $this->loadDetail($existing), 'created' => false];
        }

        // Number reservation commits independently before profile persistence.
        $patientNumber = $this->numbers->reserve();

        try {
            [$profile, $created] = DB::transaction(function () use ($userId, $personalProfileId, $patientNumber): array {
                $personalProfile = PersonalProfile::query()
                    ->whereKey($personalProfileId)
                    ->where('user_id', $userId)
                    ->lockForUpdate()
                    ->firstOrFail();
                $this->assertRoleEligibility($personalProfile, 'patient');

                $existing = PatientProfile::query()
                    ->where('personal_profile_id', $personalProfileId)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    $this->assertCanManagePatientProfile($existing, $userId);

                    return [$existing, false];
                }

                $patient = PatientProfile::query()->create([
                    'personal_profile_id' => $personalProfileId,
                    'patient_number' => $patientNumber,
                    'created_by_user_id' => $userId,
                ]);

                return [$patient, true];
            });
        } catch (QueryException $exception) {
            if (! $this->isPersonalProfileDuplicate($exception)) {
                throw $exception;
            }

            $profile = PatientProfile::query()->where('personal_profile_id', $personalProfileId)->firstOrFail();
            $this->assertCanManagePatientProfile($profile, $userId);
            $created = false;
        }

        if ($created) {
            $this->recordAudit($userId, 'usermanagement.patient_profile.created', (int) $profile->getKey());
        }

        return ['profile' => $this->loadDetail($profile), 'created' => $created];
    }

    /** @param array{full_name: string, date_of_birth: string, gender: string} $patientData */
    public function createForAnotherPerson(int $creatorUserId, array $patientData): PatientProfile
    {
        DB::transaction(function () use ($creatorUserId): void {
            $creatorProfile = $this->eligibleAccountProfile($creatorUserId, 'caregiver');
            $this->requireCaregiverProfile((int) $creatorProfile->getKey());
        });

        $patientNumber = $this->numbers->reserve();

        $patient = DB::transaction(function () use ($creatorUserId, $patientData, $patientNumber): PatientProfile {
            $creatorProfile = $this->eligibleAccountProfile($creatorUserId, 'caregiver');
            $this->requireCaregiverProfile((int) $creatorProfile->getKey());

            $personalProfile = PersonalProfile::query()->create([
                'user_id' => null,
                'full_name' => $patientData['full_name'],
                'date_of_birth' => $patientData['date_of_birth'],
                'gender' => $patientData['gender'],
                'profile_completion_status' => 'complete',
            ]);

            $patient = PatientProfile::query()->create([
                'personal_profile_id' => $personalProfile->getKey(),
                'patient_number' => $patientNumber,
                'created_by_user_id' => $creatorUserId,
            ]);

            Event::dispatch(new PatientProfileCreatedOnBehalf(
                patientProfileId: (int) $patient->getKey(),
                creatorUserId: $creatorUserId,
            ));

            return $patient;
        });

        $this->recordAudit($creatorUserId, 'usermanagement.patient_profile.created', (int) $patient->getKey());

        return $this->loadDetail($patient);
    }

    public function listAccessibleTo(int $userId, ?string $search = null, int $page = 1): LengthAwarePaginator
    {
        $representedPatientIds = $this->authorizationProfiles->patientProfileIdsForRepresentative($userId);
        $query = PatientProfile::query()
            ->join('personal_profiles as patient_personal_profiles', 'patient_personal_profiles.id', '=', 'patient_profiles.personal_profile_id')
            ->where(static function ($builder) use ($userId, $representedPatientIds): void {
                $builder->where('patient_personal_profiles.user_id', $userId);
                if ($representedPatientIds !== []) {
                    $builder->orWhereIn('patient_profiles.id', $representedPatientIds);
                }
            })
            ->select('patient_profiles.*')
            ->with('personalProfile')
            ->orderBy('patient_personal_profiles.full_name')
            ->orderBy('patient_profiles.id');

        if ($search !== null && trim($search) !== '') {
            $needle = trim($search);
            $query->where(function ($builder) use ($needle): void {
                $builder->where('patient_profiles.patient_number', 'like', '%'.$needle.'%')
                    ->orWhere('patient_personal_profiles.full_name', 'like', '%'.$needle.'%');
            });
        }

        return $query->paginate(20, ['*'], 'page', max(1, $page))->withQueryString();
    }

    public function getAccessibleTo(int $userId, int $patientProfileId): PatientProfile
    {
        $profile = PatientProfile::query()
            ->whereKey($patientProfileId)
            ->with(['personalProfile.phoneNumbers'])
            ->firstOrFail();

        $this->assertCanManagePatientProfile($profile, $userId);

        return $profile;
    }

    /** @param array<string, mixed> $attributes */
    public function updateForAuthorizedAccount(int $userId, int $patientProfileId, array $attributes): PatientProfile
    {
        [$profile, $changed] = DB::transaction(function () use ($userId, $patientProfileId, $attributes): array {
            $profile = PatientProfile::query()
                ->whereKey($patientProfileId)
                ->lockForUpdate()
                ->firstOrFail();
            $this->assertCanManagePatientProfile($profile, $userId);
            $personalProfile = PersonalProfile::query()
                ->whereKey($profile->personal_profile_id)
                ->lockForUpdate()
                ->firstOrFail();
            $personalProfile->fill($attributes);

            if (! $this->hasRequiredPatientData($personalProfile)) {
                throw ValidationException::withMessages([
                    'full_name' => 'Full name, date of birth, and gender are required for a Patient Profile.',
                ]);
            }

            $changed = $personalProfile->isDirty();
            if ($changed) {
                $personalProfile->save();
            }

            return [$profile, $changed];
        });

        if ($changed) {
            $this->recordAudit($userId, 'usermanagement.patient_personal_profile.updated', (int) $profile->getKey());
        }

        return $this->getAccessibleTo($userId, (int) $profile->getKey());
    }

    private function eligibleAccountProfile(int $userId, string $role): PersonalProfile
    {
        $profile = PersonalProfile::query()
            ->where('user_id', $userId)
            ->lockForUpdate()
            ->first();

        if ($profile === null || $profile->profile_completion_status !== 'complete') {
            throw new AuthorizationException('A complete Personal Profile is required for this operation.');
        }

        $this->assertRoleEligibility($profile, $role);

        return $profile;
    }

    private function assertRoleEligibility(PersonalProfile $profile, string $role): void
    {
        if (! $this->roleSelections->isEligibleForRoleProfile((int) $profile->getKey(), $role)) {
            throw new AuthorizationException('The selected role does not permit this Patient Profile operation.');
        }
    }

    private function requireCaregiverProfile(int $personalProfileId): void
    {
        if (! $this->caregiverProfiles->existsForPersonalProfile($personalProfileId)) {
            throw new AuthorizationException('An existing Caregiver Profile is required to create a Patient Profile for another person.');
        }
    }

    private function hasRequiredPatientData(PersonalProfile $profile): bool
    {
        return is_string($profile->full_name)
            && trim($profile->full_name) !== ''
            && $profile->date_of_birth !== null
            && in_array($profile->gender, ['male', 'female'], true);
    }

    private function assertCanManagePatientProfile(PatientProfile $profile, int $userId): void
    {
        $accountOwnerId = PersonalProfile::query()
            ->whereKey($profile->personal_profile_id)
            ->value('user_id');
        $isAccountOwner = $accountOwnerId !== null && (int) $accountOwnerId === $userId;
        $isCurrentRepresentative = in_array(
            (int) $profile->getKey(),
            $this->authorizationProfiles->patientProfileIdsForRepresentative($userId),
            true,
        );

        if (! $isAccountOwner && ! $isCurrentRepresentative) {
            throw (new ModelNotFoundException)->setModel(PatientProfile::class, [(int) $profile->getKey()]);
        }
    }

    private function isPersonalProfileDuplicate(QueryException $exception): bool
    {
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        $message = (string) ($exception->errorInfo[2] ?? $exception->getMessage());

        return match (DB::connection()->getDriverName()) {
            'mysql' => $driverCode === 1062 && str_contains($message, 'patient_profiles_personal_profile_id_unique'),
            'sqlite' => $driverCode === 19 && preg_match('/UNIQUE constraint failed:\s*patient_profiles\.personal_profile_id/i', $message) === 1,
            default => false,
        };
    }

    private function loadDetail(PatientProfile $profile): PatientProfile
    {
        return $profile->load(['personalProfile.phoneNumbers']);
    }

    private function recordAudit(int $userId, string $eventType, int $patientProfileId): void
    {
        try {
            $this->audit->record(new AuditEvent(
                eventType: $eventType,
                category: AuditCategory::General,
                actorType: AuditEvent::ACTOR_USER,
                actorId: $userId,
                subjectType: 'patient_profile',
                subjectId: $patientProfileId,
                occurredAt: Carbon::now('UTC')->toDateTimeImmutable(),
            ));
        } catch (Throwable $exception) {
            try {
                Log::channel(config('audit.operations_channel', 'operations'))->error('usermanagement.patient_profile_audit_failed', [
                    'actor_id' => $userId,
                    'event_type' => $eventType,
                    'exception_class' => $exception::class,
                ]);
            } catch (Throwable) {
                // The committed patient operation must remain successful if diagnostics fail.
            }
        }
    }
}
