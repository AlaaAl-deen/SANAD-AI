<?php

namespace App\Modules\UserManagement\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\AccessControl\Contracts\PermissionCheckContract;
use App\Modules\AccessControl\Permissions\ApprovedPermission;
use App\Modules\UserManagement\Application\AdministrativeProfileManager;
use App\Modules\UserManagement\Models\CaregiverProfile;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class AdministrativeProfileController extends Controller
{
    public function __construct(private readonly PermissionCheckContract $permissions) {}

    public function searchPersonal(Request $request, AdministrativeProfileManager $profiles): JsonResponse
    {
        $this->authorize($request, ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY);
        $filters = $this->validatedSearch($request);
        $results = $profiles->searchPersonalProfiles($this->actorId($request), $filters['q'] ?? null, $filters['page'] ?? 1, $filters['per_page'] ?? 25);

        return $this->paginated($results, static fn (PersonalProfile $profile): array => [
            'id' => $profile->getKey(),
            'full_name' => $profile->full_name,
            'profile_completion_status' => $profile->profile_completion_status,
        ]);
    }

    public function showPersonal(Request $request, int $profile, AdministrativeProfileManager $profiles): JsonResponse
    {
        $this->authorize($request, ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY);
        $record = $profiles->personalProfile($this->actorId($request), $profile);

        return response()->json(['personal_profile' => $this->personalProfilePayload($record)]);
    }

    public function searchPatients(Request $request, AdministrativeProfileManager $profiles): JsonResponse
    {
        $this->authorize($request, ApprovedPermission::PATIENT_PROFILES_VIEW_ANY);
        $filters = $this->validatedSearch($request);
        $results = $profiles->searchPatientProfiles($this->actorId($request), $filters['q'] ?? null, $filters['page'] ?? 1, $filters['per_page'] ?? 25);

        return $this->paginated($results, static fn (PatientProfile $profile): array => [
            'id' => $profile->getKey(),
            'patient_number' => $profile->patient_number,
            'full_name' => $profile->personalProfile->full_name,
        ]);
    }

    public function showPatient(Request $request, int $patientProfile, AdministrativeProfileManager $profiles): JsonResponse
    {
        $this->authorize($request, ApprovedPermission::PATIENT_PROFILES_VIEW_ANY);
        $record = $profiles->patientProfile($this->actorId($request), $patientProfile);

        return response()->json(['patient_profile' => [
            'id' => $record->getKey(),
            'patient_number' => $record->patient_number,
            'created_by_user_id' => $record->created_by_user_id,
            'personal_profile' => $this->personalProfilePayload($record->personalProfile),
        ]]);
    }

    public function searchCaregivers(Request $request, AdministrativeProfileManager $profiles): JsonResponse
    {
        $this->authorize($request, ApprovedPermission::CAREGIVER_PROFILES_VIEW_ANY);
        $filters = $this->validatedSearch($request);
        $results = $profiles->searchCaregiverProfiles($this->actorId($request), $filters['q'] ?? null, $filters['page'] ?? 1, $filters['per_page'] ?? 25);

        return $this->paginated($results, static fn (CaregiverProfile $profile): array => [
            'id' => $profile->getKey(),
            'full_name' => $profile->personalProfile->full_name,
        ]);
    }

    public function showCaregiver(Request $request, int $caregiverProfile, AdministrativeProfileManager $profiles): JsonResponse
    {
        $this->authorize($request, ApprovedPermission::CAREGIVER_PROFILES_VIEW_ANY);
        $record = $profiles->caregiverProfile($this->actorId($request), $caregiverProfile);

        return response()->json(['caregiver_profile' => [
            'id' => $record->getKey(),
            'personal_profile' => $this->personalProfilePayload($record->personalProfile),
        ]]);
    }

    public function deletePhone(Request $request, int $profile, int $phoneNumber, AdministrativeProfileManager $profiles): JsonResponse
    {
        $this->authorize($request, ApprovedPermission::PROFILE_PHONE_NUMBERS_DELETE);
        $profiles->deletePhoneNumber($this->actorId($request), $profile, $phoneNumber);

        return response()->json(['deleted' => true], 200);
    }

    private function authorize(Request $request, string $permission): void
    {
        abort_unless($this->permissions->allows($request->user(), $permission), 403);
    }

    /** @return array{q?: string, page?: int, per_page?: int} */
    private function validatedSearch(Request $request): array
    {
        return $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
    }

    private function actorId(Request $request): int
    {
        return (int) $request->user()->getAuthIdentifier();
    }

    private function paginated(LengthAwarePaginator $results, callable $serialize): JsonResponse
    {
        return response()->json([
            'data' => $results->getCollection()->map($serialize)->values()->all(),
            'meta' => [
                'current_page' => $results->currentPage(),
                'last_page' => $results->lastPage(),
                'per_page' => $results->perPage(),
                'total' => $results->total(),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function personalProfilePayload(PersonalProfile $profile): array
    {
        return [
            'id' => $profile->getKey(),
            'user_id' => $profile->user_id,
            'full_name' => $profile->full_name,
            'date_of_birth' => $profile->date_of_birth?->toDateString(),
            'gender' => $profile->gender,
            'address' => $profile->address,
            'profile_completion_status' => $profile->profile_completion_status,
            'roles' => $profile->relationLoaded('roleSelections') ? $profile->roleSelections->pluck('role')->all() : [],
            'phone_numbers' => $profile->relationLoaded('phoneNumbers') ? $profile->phoneNumbers->map(static fn ($phone): array => [
                'id' => $phone->getKey(),
                'phone_number' => $phone->phone_number,
            ])->values()->all() : [],
        ];
    }
}
