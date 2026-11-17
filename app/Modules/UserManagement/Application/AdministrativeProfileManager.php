<?php

namespace App\Modules\UserManagement\Application;

use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditCategory;
use App\Modules\Audit\Data\AuditEvent;
use App\Modules\UserManagement\Models\CaregiverProfile;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AdministrativeProfileManager
{
    public function __construct(private readonly AuditRecorder $audit) {}

    public function searchPersonalProfiles(int $actorId, ?string $search, int $page, int $perPage): LengthAwarePaginator
    {
        $builder = PersonalProfile::query()->orderBy('full_name')->orderBy('id');

        if ($search !== null && trim($search) !== '') {
            $needle = '%'.trim($search).'%';
            $builder->where('full_name', 'like', $needle);
        }

        $results = $this->paginate($builder, $page, $perPage);
        $this->recordAccess($actorId, 'usermanagement.admin.personal_profiles.searched');

        return $results;
    }

    public function personalProfile(int $actorId, int $profileId): PersonalProfile
    {
        $profile = PersonalProfile::query()->with(['phoneNumbers', 'roleSelections'])->findOrFail($profileId);
        $this->recordAccess($actorId, 'usermanagement.admin.personal_profile.viewed', 'personal_profile', $profileId);

        return $profile;
    }

    public function searchPatientProfiles(int $actorId, ?string $search, int $page, int $perPage): LengthAwarePaginator
    {
        $builder = PatientProfile::query()
            ->join('personal_profiles as patient_personal_profiles', 'patient_personal_profiles.id', '=', 'patient_profiles.personal_profile_id')
            ->select('patient_profiles.*')
            ->with('personalProfile')
            ->orderBy('patient_personal_profiles.full_name')
            ->orderBy('patient_profiles.id');

        if ($search !== null && trim($search) !== '') {
            $needle = '%'.trim($search).'%';
            $builder->where(function (Builder $query) use ($needle): void {
                $query->where('patient_personal_profiles.full_name', 'like', $needle)
                    ->orWhere('patient_profiles.patient_number', 'like', $needle);
            });
        }

        $results = $this->paginate($builder, $page, $perPage);
        $this->recordAccess($actorId, 'usermanagement.admin.patient_profiles.searched');

        return $results;
    }

    public function patientProfile(int $actorId, int $profileId): PatientProfile
    {
        $profile = PatientProfile::query()->with(['personalProfile.phoneNumbers'])->findOrFail($profileId);
        $this->recordAccess($actorId, 'usermanagement.admin.patient_profile.viewed', 'patient_profile', $profileId);

        return $profile;
    }

    public function searchCaregiverProfiles(int $actorId, ?string $search, int $page, int $perPage): LengthAwarePaginator
    {
        $builder = CaregiverProfile::query()
            ->join('personal_profiles as caregiver_personal_profiles', 'caregiver_personal_profiles.id', '=', 'caregiver_profiles.personal_profile_id')
            ->select('caregiver_profiles.*')
            ->with('personalProfile')
            ->orderBy('caregiver_personal_profiles.full_name')
            ->orderBy('caregiver_profiles.id');

        if ($search !== null && trim($search) !== '') {
            $needle = '%'.trim($search).'%';
            $builder->where('caregiver_personal_profiles.full_name', 'like', $needle);
        }

        $results = $this->paginate($builder, $page, $perPage);
        $this->recordAccess($actorId, 'usermanagement.admin.caregiver_profiles.searched');

        return $results;
    }

    public function caregiverProfile(int $actorId, int $profileId): CaregiverProfile
    {
        $profile = CaregiverProfile::query()->with(['personalProfile.phoneNumbers', 'personalProfile.roleSelections'])->findOrFail($profileId);
        $this->recordAccess($actorId, 'usermanagement.admin.caregiver_profile.viewed', 'caregiver_profile', $profileId);

        return $profile;
    }

    public function deletePhoneNumber(int $actorId, int $profileId, int $phoneId): void
    {
        try {
            DB::transaction(function () use ($profileId, $phoneId): void {
                $profile = PersonalProfile::query()->whereKey($profileId)->lockForUpdate()->firstOrFail();
                $phone = $profile->phoneNumbers()
                    ->whereKey($phoneId)
                    ->lockForUpdate()
                    ->first(['id', 'personal_profile_id']);

                if ($phone === null) {
                    throw (new ModelNotFoundException)->setModel('ProfilePhoneNumber');
                }

                $deleted = $profile->phoneNumbers()->whereKey($phoneId)->delete();

                if ($deleted !== 1) {
                    throw (new ModelNotFoundException)->setModel('ProfilePhoneNumber');
                }
            });
        } catch (Throwable $exception) {
            $this->recordPhoneDeletion($actorId, $profileId, $phoneId, 'failure');
            throw $exception;
        }

        $this->recordPhoneDeletion($actorId, $profileId, $phoneId, 'success');
    }

    private function paginate(Builder $builder, int $page, int $perPage): LengthAwarePaginator
    {
        return $builder->paginate(min(max($perPage, 1), 100), ['*'], 'page', max($page, 1));
    }

    private function recordAccess(int $actorId, string $eventType, ?string $subjectType = null, ?int $subjectId = null): void
    {
        $this->record($actorId, $eventType, $subjectType, $subjectId);
    }

    private function recordPhoneDeletion(int $actorId, int $profileId, int $phoneId, string $outcome): void
    {
        $this->record(
            $actorId,
            $outcome === 'success'
                ? 'usermanagement.admin.profile_phone_number.deleted'
                : 'usermanagement.admin.profile_phone_number.deletion_failed',
            'profile_phone_number',
            $phoneId,
            ['profile_id' => $profileId, 'outcome' => $outcome],
        );
    }

    private function record(int $actorId, string $eventType, ?string $subjectType = null, ?int $subjectId = null, array $metadata = []): void
    {
        try {
            $this->audit->record(new AuditEvent(
                eventType: $eventType,
                category: str_starts_with($eventType, 'usermanagement.admin.profile_phone_number.') ? AuditCategory::Security : AuditCategory::General,
                actorType: AuditEvent::ACTOR_USER,
                actorId: $actorId,
                subjectType: $subjectType,
                subjectId: $subjectId,
                occurredAt: Carbon::now('UTC')->toDateTimeImmutable(),
                metadata: $metadata,
            ));
        } catch (Throwable $exception) {
            try {
                Log::channel(config('audit.operations_channel', 'operations'))->error('usermanagement.admin.audit_event_failed', [
                    'actor_id' => $actorId,
                    'event_type' => $eventType,
                    'exception_class' => $exception::class,
                ]);
            } catch (Throwable) {
                // The established audit policy is fail-open, including diagnostics failure.
            }
        }
    }
}
