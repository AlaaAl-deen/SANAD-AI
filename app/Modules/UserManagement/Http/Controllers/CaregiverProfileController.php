<?php

namespace App\Modules\UserManagement\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\UserManagement\Application\CaregiverProfileManager;
use App\Modules\UserManagement\Application\PersonalProfileManager;
use App\Modules\UserManagement\Models\CaregiverProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CaregiverProfileController extends Controller
{
    public function show(Request $request, CaregiverProfileManager $caregivers, PersonalProfileManager $profiles): View|JsonResponse
    {
        $userId = (int) $request->user()->getAuthIdentifier();
        $caregiverProfile = $caregivers->findForOwner($userId);

        if ($request->expectsJson()) {
            return response()->json(['caregiver_profile' => $caregiverProfile === null ? null : $this->payload($caregiverProfile)]);
        }

        $personalProfile = $profiles->getForUser($userId);

        return view('user-management::caregivers.show', [
            'caregiverProfile' => $caregiverProfile,
            'canCreate' => $personalProfile->roleSelections->contains('role', 'caregiver'),
        ]);
    }

    public function store(Request $request, CaregiverProfileManager $caregivers): JsonResponse|RedirectResponse
    {
        $result = $caregivers->createForOwner((int) $request->user()->getAuthIdentifier());

        if ($request->expectsJson()) {
            return response()->json([
                'caregiver_profile' => $this->payload($result['profile']),
                'created' => $result['created'],
            ], $result['created'] ? 201 : 200);
        }

        return redirect()->route('usermanagement.caregiver-profile.show')
            ->with('status', $result['created'] ? 'Caregiver Profile created.' : 'Your Caregiver Profile already exists.');
    }

    /** @return array{id: int|string, created_at: ?string, updated_at: ?string} */
    private function payload(CaregiverProfile $profile): array
    {
        return [
            'id' => $profile->getKey(),
            'created_at' => $profile->created_at?->toISOString(),
            'updated_at' => $profile->updated_at?->toISOString(),
        ];
    }
}
