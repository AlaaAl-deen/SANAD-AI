<?php

namespace App\Modules\UserManagement\Application;

use App\Modules\UserManagement\Contracts\PatientAuthorizationProfileContract;
use App\Modules\UserManagement\Data\CaregiverNetworkSummary;
use App\Modules\UserManagement\Data\PatientNetworkSummary;
use App\Modules\UserManagement\Models\AuthorizedRepresentativeAssignment;
use App\Modules\UserManagement\Models\CaregiverProfile;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Support\Facades\DB;

final class CareNetworkProfileGateway implements PatientAuthorizationProfileContract
{
    public function __construct(private readonly InitialRoleSelectionManager $roles) {}

    public function patientSummary(int $patientProfileId): ?PatientNetworkSummary
    {
        $patient = PatientProfile::query()->with('personalProfile')->find($patientProfileId);
        if ($patient === null || $patient->personalProfile === null) {
            return null;
        }

        return new PatientNetworkSummary(
            patientProfileId: (int) $patient->getKey(),
            accountOwnerId: $patient->personalProfile->user_id === null ? null : (int) $patient->personalProfile->user_id,
            displayName: (string) $patient->personalProfile->full_name,
        );
    }

    public function currentAuthorizedRepresentativeAccountId(int $patientProfileId): ?int
    {
        if ($patientProfileId < 1) {
            return null;
        }

        $representativeId = AuthorizedRepresentativeAssignment::query()
            ->where('patient_profile_id', $patientProfileId)
            ->value('representative_user_id');

        return $representativeId === null ? null : (int) $representativeId;
    }

    public function patientProfileIdsForRepresentative(int $representativeUserId): array
    {
        if ($representativeUserId < 1) {
            return [];
        }

        return AuthorizedRepresentativeAssignment::query()
            ->where('representative_user_id', $representativeUserId)
            ->orderBy('patient_profile_id')
            ->pluck('patient_profile_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    public function eligiblePatientSummaryForAccount(int $userId): ?PatientNetworkSummary
    {
        return DB::transaction(function () use ($userId): ?PatientNetworkSummary {
            $personalProfile = PersonalProfile::query()->where('user_id', $userId)->lockForUpdate()->first();
            if ($personalProfile === null || $personalProfile->profile_completion_status !== 'complete'
                || ! $this->roles->isEligibleForRoleProfile((int) $personalProfile->getKey(), 'patient')) {
                return null;
            }

            $patient = PatientProfile::query()->where('personal_profile_id', $personalProfile->getKey())->first();
            if ($patient === null) {
                return null;
            }

            return new PatientNetworkSummary(
                patientProfileId: (int) $patient->getKey(),
                accountOwnerId: (int) $userId,
                displayName: (string) $personalProfile->full_name,
            );
        });
    }

    public function patientSummariesForAccount(int $userId): array
    {
        return PatientProfile::query()
            ->where('created_by_user_id', $userId)
            ->orWhereHas('personalProfile', static fn ($query) => $query->where('user_id', $userId))
            ->with('personalProfile')
            ->orderBy('id')
            ->get()
            ->map(static fn (PatientProfile $patient): PatientNetworkSummary => new PatientNetworkSummary(
                patientProfileId: (int) $patient->getKey(),
                accountOwnerId: $patient->personalProfile->user_id === null ? null : (int) $patient->personalProfile->user_id,
                displayName: (string) $patient->personalProfile->full_name,
            ))
            ->all();
    }

    public function eligibleCaregiverSummary(int $userId): ?CaregiverNetworkSummary
    {
        return DB::transaction(function () use ($userId): ?CaregiverNetworkSummary {
            $profile = PersonalProfile::query()->where('user_id', $userId)->lockForUpdate()->first();
            if ($profile === null || $profile->profile_completion_status !== 'complete'
                || ! $this->roles->isEligibleForRoleProfile((int) $profile->getKey(), 'caregiver')
                || ! CaregiverProfile::query()->where('personal_profile_id', $profile->getKey())->exists()) {
                return null;
            }

            return new CaregiverNetworkSummary($userId, (string) $profile->full_name);
        });
    }

    public function caregiverDisplayName(int $userId): ?string
    {
        $profile = PersonalProfile::query()->where('user_id', $userId)->first();

        return $profile?->full_name;
    }
}
