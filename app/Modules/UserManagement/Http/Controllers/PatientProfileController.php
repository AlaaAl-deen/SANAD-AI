<?php

namespace App\Modules\UserManagement\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\UserManagement\Application\PatientProfileManager;
use App\Modules\UserManagement\Domain\PatientNumberSequenceExhausted;
use App\Modules\UserManagement\Models\PatientProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PatientProfileController extends Controller
{
    public function index(Request $request, PatientProfileManager $profiles): View|JsonResponse
    {
        $filters = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ]);

        $patients = $profiles->listAccessibleTo(
            (int) $request->user()->getAuthIdentifier(),
            $filters['q'] ?? null,
            $filters['page'] ?? 1,
        );

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $patients->getCollection()->map(fn (PatientProfile $profile): array => $this->listPayload($profile))->all(),
                'meta' => [
                    'current_page' => $patients->currentPage(),
                    'last_page' => $patients->lastPage(),
                    'per_page' => $patients->perPage(),
                    'total' => $patients->total(),
                ],
            ]);
        }

        return view('user-management::patients.index', compact('patients'));
    }

    public function createSelf(): View
    {
        return view('user-management::patients.create-self');
    }

    public function createOther(): View
    {
        return view('user-management::patients.create-other');
    }

    public function storeSelf(Request $request, PatientProfileManager $profiles): JsonResponse|RedirectResponse
    {
        try {
            $result = $profiles->createForSelf((int) $request->user()->getAuthIdentifier());
        } catch (PatientNumberSequenceExhausted) {
            return $this->sequenceExhaustedResponse($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['patient' => $this->detailPayload($result['profile'])], $result['created'] ? 201 : 200);
        }

        return redirect()->route('usermanagement.patients.show', ['patientProfile' => $result['profile']->getKey()])
            ->with('status', $result['created'] ? 'Patient Profile created.' : 'Your Patient Profile already exists.');
    }

    public function storeOther(Request $request, PatientProfileManager $profiles): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'date_of_birth' => ['required', 'date'],
            'gender' => ['required', 'string', 'in:male,female'],
        ]);

        try {
            $patient = $profiles->createForAnotherPerson(
                (int) $request->user()->getAuthIdentifier(),
                $data,
            );
        } catch (PatientNumberSequenceExhausted) {
            return $this->sequenceExhaustedResponse($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['patient' => $this->detailPayload($patient)], 201);
        }

        return redirect()->route('usermanagement.patients.show', ['patientProfile' => $patient->getKey()])
            ->with('status', 'Patient Profile created.');
    }

    public function show(Request $request, int $patientProfile, PatientProfileManager $profiles): View|JsonResponse
    {
        $profile = $profiles->getAccessibleTo(
            (int) $request->user()->getAuthIdentifier(),
            $patientProfile,
        );

        if ($request->expectsJson()) {
            return response()->json(['patient' => $this->detailPayload($profile)]);
        }

        return view('user-management::patients.show', compact('profile'));
    }

    public function update(Request $request, int $patientProfile, PatientProfileManager $profiles): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'full_name' => ['sometimes', 'required', 'string', 'max:255'],
            'date_of_birth' => ['sometimes', 'required', 'date'],
            'gender' => ['sometimes', 'required', 'string', 'in:male,female'],
            'address' => ['sometimes', 'nullable', 'string'],
        ]);

        $profile = $profiles->updateForAuthorizedAccount(
            (int) $request->user()->getAuthIdentifier(),
            $patientProfile,
            $data,
        );

        if ($request->expectsJson()) {
            return response()->json(['patient' => $this->detailPayload($profile)]);
        }

        return redirect()->route('usermanagement.patients.show', ['patientProfile' => $patientProfile])
            ->with('status', 'Patient details updated.');
    }

    /** @return array<string, mixed> */
    private function listPayload(PatientProfile $profile): array
    {
        return [
            'id' => $profile->getKey(),
            'patient_number' => $profile->patient_number,
            'full_name' => $profile->personalProfile->full_name,
            'date_of_birth' => $profile->personalProfile->date_of_birth?->toDateString(),
            'gender' => $profile->personalProfile->gender,
            'created_at' => $profile->created_at?->toISOString(),
        ];
    }

    /** @return array<string, mixed> */
    private function detailPayload(PatientProfile $profile): array
    {
        return [
            ...$this->listPayload($profile),
            'personal_profile' => [
                'address' => $profile->personalProfile->address,
                'phone_numbers' => $profile->personalProfile->phoneNumbers->map(static fn ($phone): array => [
                    'id' => $phone->getKey(),
                    'phone_number' => $phone->phone_number,
                ])->values()->all(),
            ],
        ];
    }

    private function sequenceExhaustedResponse(Request $request): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json([
                'error' => 'PATIENT_NUMBER_SEQUENCE_EXHAUSTED',
                'message' => 'No further Patient Profiles can be created because the approved patient-number sequence is exhausted.',
            ], 503);
        }

        return back()->withErrors([
            'patient_number' => 'No further Patient Profiles can be created because the approved patient-number sequence is exhausted.',
        ]);
    }
}
