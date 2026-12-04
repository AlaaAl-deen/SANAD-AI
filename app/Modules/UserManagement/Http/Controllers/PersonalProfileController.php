<?php

namespace App\Modules\UserManagement\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\UserManagement\Application\PersonalProfileManager;
use App\Modules\Telegram\Application\TelegramAccountLinkingService;
use App\Modules\UserManagement\Domain\ProfileCompletionUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Throwable;

class PersonalProfileController extends Controller
{
    public function show(Request $request, PersonalProfileManager $profiles, TelegramAccountLinkingService $telegramLinking): View|JsonResponse
    {
        $profile = $profiles->getForUser((int) $request->user()->getAuthIdentifier());

        if ($request->expectsJson()) {
            return response()->json(['profile' => $this->profilePayload($profile)]);
        }

        $userId = (int) $request->user()->getAuthIdentifier();
        $telegramLinked = $telegramLinking->linked($userId);
        $telegramPendingExpiresAt = $telegramLinked ? null : $telegramLinking->pendingExpiresAt($userId);

        return view('user-management::profile.show', [
            'profile' => $profile,
            'completionPage' => $request->routeIs('usermanagement.profile.completion.show'),
            'selectedRoles' => $profile->roleSelections->pluck('role')->all(),
            'telegramLinked' => $telegramLinked,
            'telegramPendingExpiresAt' => $telegramPendingExpiresAt,
            'telegramLinkExpired' => $telegramPendingExpiresAt?->isPast() ?? false,
        ]);
    }

    public function update(Request $request, PersonalProfileManager $profiles): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'full_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'date_of_birth' => ['sometimes', 'nullable', 'date'],
            'gender' => ['sometimes', 'nullable', 'string', 'in:male,female'],
            'address' => ['sometimes', 'nullable', 'string'],
            'roles' => ['sometimes', 'required', 'array', 'min:1', 'max:2'],
            'roles.*' => ['required', 'string', 'in:patient,caregiver', 'distinct:strict'],
        ]);

        $roles = $validated['roles'] ?? null;
        unset($validated['roles']);

        try {
            $profile = $profiles->updateForUser(
                (int) $request->user()->getAuthIdentifier(),
                $validated,
                $roles,
            );
        } catch (ProfileCompletionUnavailable $exception) {
            try {
                Log::channel(config('audit.operations_channel', 'operations'))->error('usermanagement.profile_completion_unavailable', [
                    'actor_id' => (int) $request->user()->getAuthIdentifier(),
                    'exception_class' => ($exception->getPrevious() ?? $exception)::class,
                ]);
            } catch (Throwable) {
                // A diagnostics failure must not change the safe 503 response.
            }

            if ($request->expectsJson()) {
                return response()->json([
                    'error' => 'PROFILE_COMPLETION_UNAVAILABLE',
                    'message' => 'Profile completion could not be verified. Try again later.',
                ], 503);
            }

            return back()->withErrors([
                'profile' => 'Profile completion could not be verified. Try again later.',
            ])->withInput($request->except(['roles']));
        }

        if ($request->expectsJson()) {
            return response()->json(['profile' => $this->profilePayload($profile)]);
        }

        $destination = $profile->profile_completion_status === 'complete'
            ? 'usermanagement.profile.show'
            : 'usermanagement.profile.completion.show';

        return redirect()->route($destination)->with('status', 'Your profile has been saved.');
    }

    public function addPhone(Request $request, PersonalProfileManager $profiles): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'phone_number' => ['required', 'string', 'max:32'],
        ]);

        $phone = $profiles->addPhoneNumber((int) $request->user()->getAuthIdentifier(), $validated['phone_number']);

        if ($request->expectsJson()) {
            return response()->json(['phone_number' => $phone->only(['id', 'phone_number'])], 201);
        }

        return back()->with('status', 'Phone number added.');
    }

    public function updatePhone(Request $request, int $phoneNumber, PersonalProfileManager $profiles): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'phone_number' => ['required', 'string', 'max:32'],
        ]);

        $phone = $profiles->updatePhoneNumber(
            (int) $request->user()->getAuthIdentifier(),
            $phoneNumber,
            $validated['phone_number'],
        );

        if ($request->expectsJson()) {
            return response()->json(['phone_number' => $phone->only(['id', 'phone_number'])]);
        }

        return back()->with('status', 'Phone number updated.');
    }

    public function deletePhone(Request $request, int $phoneNumber, PersonalProfileManager $profiles): JsonResponse|RedirectResponse
    {
        $profiles->deletePhoneNumber((int) $request->user()->getAuthIdentifier(), $phoneNumber);

        if ($request->expectsJson()) {
            return response()->json([], 204);
        }

        return back()->with('status', 'Phone number removed.');
    }

    /** @return array<string, mixed> */
    private function profilePayload(\App\Modules\UserManagement\Models\PersonalProfile $profile): array
    {
        return [
            'id' => $profile->getKey(),
            'full_name' => $profile->full_name,
            'date_of_birth' => $profile->date_of_birth?->toDateString(),
            'gender' => $profile->gender,
            'address' => $profile->address,
            'profile_completion_status' => $profile->profile_completion_status,
            'roles' => $profile->roleSelections->pluck('role')->all(),
            'phone_numbers' => $profile->phoneNumbers->map(static fn ($phone): array => [
                'id' => $phone->getKey(),
                'phone_number' => $phone->phone_number,
            ])->values()->all(),
        ];
    }
}
