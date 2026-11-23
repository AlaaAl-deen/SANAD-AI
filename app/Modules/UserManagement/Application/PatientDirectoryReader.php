<?php

namespace App\Modules\UserManagement\Application;

use App\Modules\UserManagement\Contracts\PatientAuthorizationProfileContract;
use App\Modules\UserManagement\Contracts\PatientDirectoryReadContract;
use App\Modules\UserManagement\Data\PatientDirectoryEntry;
use App\Modules\UserManagement\Data\OwnedPatientDirectoryEntry;
use App\Modules\UserManagement\Data\PaginatedOwnedPatientDirectoryEntries;
use App\Modules\UserManagement\Models\PatientProfile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class PatientDirectoryReader implements PatientDirectoryReadContract
{
    public function __construct(private readonly PatientAuthorizationProfileContract $authorizationProfiles) {}

    public function workspaceIdentityForAccount(int $accountId, int $patientProfileId): ?PatientDirectoryEntry
    {
        if ($accountId < 1 || $patientProfileId < 1) {
            return null;
        }

        $patient = PatientProfile::query()
            ->join('personal_profiles as patient_personal_profiles', 'patient_personal_profiles.id', '=', 'patient_profiles.personal_profile_id')
            ->where('patient_profiles.id', $patientProfileId)
            ->where(static function ($query) use ($accountId): void {
                $query->where('patient_personal_profiles.user_id', $accountId)
                    ->orWhereExists(static function ($representativeQuery) use ($accountId): void {
                        $representativeQuery->selectRaw('1')
                            ->from('authorized_representative_assignments')
                            ->whereColumn('authorized_representative_assignments.patient_profile_id', 'patient_profiles.id')
                            ->where('authorized_representative_assignments.representative_user_id', $accountId);
                    });
            })
            ->select(['patient_profiles.id', 'patient_profiles.patient_number', 'patient_personal_profiles.full_name'])
            ->first();

        return $patient === null ? null : new PatientDirectoryEntry(
            (int) $patient->id,
            (string) $patient->patient_number,
            (string) $patient->full_name,
        );
    }

    /** @return list<PatientDirectoryEntry> */
    public function ownedOrRepresentedForAccount(int $accountId, ?string $search = null): array
    {
        if ($accountId < 1) {
            return [];
        }

        $representedPatientIds = $this->authorizationProfiles->patientProfileIdsForRepresentative($accountId);
        $query = $this->directoryQuery()
            ->where(static function ($builder) use ($accountId, $representedPatientIds): void {
                $builder->where('patient_personal_profiles.user_id', $accountId);
                if ($representedPatientIds !== []) {
                    $builder->orWhereIn('patient_profiles.id', $representedPatientIds);
                }
            });

        return $this->applySearch($query, $search)->get()
            ->map(fn (PatientProfile $patient): PatientDirectoryEntry => $this->entry($patient))
            ->all();
    }

    /**
     * @param list<int> $patientProfileIds
     * @return list<PatientDirectoryEntry>
     */
    public function forPatientProfileIds(array $patientProfileIds, ?string $search = null): array
    {
        $patientProfileIds = array_values(array_unique(array_filter(
            $patientProfileIds,
            static fn (int $patientProfileId): bool => $patientProfileId > 0,
        )));
        if ($patientProfileIds === []) {
            return [];
        }

        return $this->applySearch(
            $this->directoryQuery()->whereIn('patient_profiles.id', $patientProfileIds),
            $search,
        )->get()->map(fn (PatientProfile $patient): PatientDirectoryEntry => $this->entry($patient))->all();
    }

    /** @param list<int> $patientProfileIds @return list<PatientDirectoryEntry> */
    public function resolvePatientProfileIds(array $patientProfileIds): array
    {
        $ids = [];
        foreach ($patientProfileIds as $patientProfileId) {
            if (is_int($patientProfileId) && $patientProfileId > 0) {
                $ids[$patientProfileId] = $patientProfileId;
            }
        }
        $ids = array_values($ids);
        if (count($ids) > 100) {
            throw new InvalidArgumentException('At most 100 distinct patient profile IDs may be resolved at once.');
        }
        if ($ids === []) {
            return [];
        }

        $rows = DB::table('patient_profiles')
            ->join('personal_profiles', 'personal_profiles.id', '=', 'patient_profiles.personal_profile_id')
            ->whereIn('patient_profiles.id', $ids)
            ->select(['patient_profiles.id as patient_profile_id', 'patient_profiles.patient_number', 'personal_profiles.full_name'])
            ->get()->keyBy('patient_profile_id');
        $entries = [];
        foreach ($ids as $id) {
            $row = $rows->get($id);
            if ($row !== null) {
                $entries[] = new PatientDirectoryEntry((int) $row->patient_profile_id, (string) $row->patient_number, (string) $row->full_name);
            }
        }

        return $entries;
    }

    public function paginateOwnedOrRepresentedForAccount(
        int $accountId,
        ?string $search,
        int $page,
        int $perPage = 20,
    ): PaginatedOwnedPatientDirectoryEntries {
        $page = max(1, $page);
        $perPage = min(100, max(1, $perPage));
        if ($accountId < 1) {
            return new PaginatedOwnedPatientDirectoryEntries([], 0, 1, $perPage, 1);
        }

        $query = PatientProfile::query()
            ->join('personal_profiles as patient_personal_profiles', 'patient_personal_profiles.id', '=', 'patient_profiles.personal_profile_id')
            ->where(static function ($builder) use ($accountId): void {
                $builder->where('patient_personal_profiles.user_id', $accountId)
                    ->orWhereExists(static function ($representativeQuery) use ($accountId): void {
                        $representativeQuery->selectRaw('1')
                            ->from('authorized_representative_assignments')
                            ->whereColumn('authorized_representative_assignments.patient_profile_id', 'patient_profiles.id')
                            ->where('authorized_representative_assignments.representative_user_id', $accountId);
                    });
            })
            ->select('patient_profiles.*')
            ->with('personalProfile')
            ->orderBy('patient_personal_profiles.full_name')
            ->orderBy('patient_profiles.id');

        $query = $this->applySearch($query, $search);
        $total = (int) (clone $query)->count('patient_profiles.id');
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = $total === 0 ? 1 : min($page, $lastPage);
        $profiles = $query->offset(($page - 1) * $perPage)->limit($perPage)->get();
        $entries = $profiles->map(static function (PatientProfile $patient): OwnedPatientDirectoryEntry {
            $profile = $patient->personalProfile;

            return new OwnedPatientDirectoryEntry(
                patientProfileId: (int) $patient->getKey(),
                patientNumber: (string) $patient->patient_number,
                fullName: (string) $profile->full_name,
                dateOfBirth: $profile->date_of_birth?->toDateString(),
                gender: $profile->gender === null ? null : (string) $profile->gender,
                createdAt: $patient->created_at->toDateString(),
            );
        })->all();

        return new PaginatedOwnedPatientDirectoryEntries($entries, $total, $page, $perPage, $lastPage);
    }

    /** @param list<int> $candidatePatientProfileIds @return list<PatientDirectoryEntry> */
    public function resolveCaregiverDirectoryEntries(int $accountId, array $candidatePatientProfileIds): array
    {
        $ids = [];
        foreach ($candidatePatientProfileIds as $candidatePatientProfileId) {
            if (is_int($candidatePatientProfileId) && $candidatePatientProfileId > 0) {
                $ids[$candidatePatientProfileId] = $candidatePatientProfileId;
            }
        }
        $ids = array_values($ids);
        if (count($ids) > 100) {
            throw new InvalidArgumentException('At most 100 distinct patient profile IDs may be resolved at once.');
        }
        if ($accountId < 1 || $ids === []) {
            return [];
        }

        $rows = DB::table('patient_profiles')
            ->join('personal_profiles', 'personal_profiles.id', '=', 'patient_profiles.personal_profile_id')
            ->whereIn('patient_profiles.id', $ids)
            ->where(static function ($ownerQuery) use ($accountId): void {
                $ownerQuery->whereNull('personal_profiles.user_id')
                    ->orWhere('personal_profiles.user_id', '<>', $accountId);
            })
            ->whereNotExists(static function ($representativeQuery) use ($accountId): void {
                $representativeQuery->selectRaw('1')
                    ->from('authorized_representative_assignments')
                    ->whereColumn('authorized_representative_assignments.patient_profile_id', 'patient_profiles.id')
                    ->where('authorized_representative_assignments.representative_user_id', $accountId);
            })
            ->select(['patient_profiles.id as patient_profile_id', 'patient_profiles.patient_number', 'personal_profiles.full_name'])
            ->get()
            ->keyBy('patient_profile_id');

        $entries = [];
        foreach ($ids as $id) {
            $row = $rows->get($id);
            if ($row !== null) {
                $entries[] = new PatientDirectoryEntry(
                    (int) $row->patient_profile_id,
                    (string) $row->patient_number,
                    (string) $row->full_name,
                );
            }
        }

        return $entries;
    }

    private function directoryQuery()
    {
        return PatientProfile::query()
            ->join('personal_profiles as patient_personal_profiles', 'patient_personal_profiles.id', '=', 'patient_profiles.personal_profile_id')
            ->select('patient_profiles.*')
            ->with('personalProfile')
            ->orderBy('patient_personal_profiles.full_name')
            ->orderBy('patient_profiles.id');
    }

    private function applySearch($query, ?string $search)
    {
        $search = $search === null ? null : trim($search);
        if ($search === null || $search === '') {
            return $query;
        }

        return $query->where(function ($builder) use ($search): void {
            $builder->where('patient_profiles.patient_number', 'like', '%'.$search.'%')
                ->orWhere('patient_personal_profiles.full_name', 'like', '%'.$search.'%');
        });
    }

    private function entry(PatientProfile $patient): PatientDirectoryEntry
    {
        return new PatientDirectoryEntry(
            patientProfileId: (int) $patient->getKey(),
            patientNumber: (string) $patient->patient_number,
            fullName: (string) $patient->personalProfile->full_name,
        );
    }
}
