<?php

namespace App\Modules\CareNetwork\Application;

use App\Modules\CareNetwork\Contracts\ActiveLinkedPatientReferenceContract;
use App\Modules\CareNetwork\Data\ActiveLinkedPatientReference;
use App\Modules\CareNetwork\Data\PaginatedActiveLinkedPatientReferences;
use App\Modules\CareNetwork\Domain\CareRelationshipStatus;
use App\Modules\CareNetwork\Models\CareRelationship;
use Illuminate\Support\Facades\DB;

final class ActiveLinkedPatientReferenceReader implements ActiveLinkedPatientReferenceContract
{
    /**
     * @return list<ActiveLinkedPatientReference>
     */
    public function forCaregiverAccount(int $caregiverAccountId): array
    {
        if ($caregiverAccountId < 1) {
            return [];
        }

        return CareRelationship::query()
            ->where('caregiver_user_id', $caregiverAccountId)
            ->where('status', CareRelationshipStatus::Active->value)
            ->select('patient_profile_id')
            ->distinct()
            ->orderBy('patient_profile_id')
            ->pluck('patient_profile_id')
            ->map(static fn ($patientProfileId): ActiveLinkedPatientReference => new ActiveLinkedPatientReference((int) $patientProfileId))
            ->all();
    }

    public function paginateForCaregiverAccount(
        int $caregiverAccountId,
        int $page = 1,
        int $perPage = 20,
    ): PaginatedActiveLinkedPatientReferences {
        $page = max(1, $page);
        $perPage = min(100, max(1, $perPage));

        $eligible = CareRelationship::query()
            ->where('caregiver_user_id', $caregiverAccountId)
            ->where('status', CareRelationshipStatus::Active->value)
            ->select('patient_profile_id')
            ->distinct();

        $total = $caregiverAccountId > 0
            ? (int) DB::query()->fromSub(clone $eligible, 'active_patient_references')->count()
            : 0;
        $lastPage = max(1, (int) ceil($total / $perPage));
        $references = $caregiverAccountId > 0 && $page <= $lastPage
            ? $eligible->orderBy('patient_profile_id')->offset(($page - 1) * $perPage)->limit($perPage)->pluck('patient_profile_id')
                ->map(static fn ($id): ActiveLinkedPatientReference => new ActiveLinkedPatientReference((int) $id))->all()
            : [];

        return new PaginatedActiveLinkedPatientReferences(
            $references,
            $total,
            $page,
            $perPage,
            $lastPage,
        );
    }
}
