<?php

namespace App\Modules\UserManagement\Application;

use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\PersonalProfile;
use App\Modules\UserManagement\Models\PersonalProfileRoleSelection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use LogicException;

class InitialRoleSelectionManager implements InitialRoleSelectionContract
{
    private const SUPPORTED_ROLES = ['patient', 'caregiver'];

    public function replaceForProfile(int $personalProfileId, array $roles): array
    {
        $roles = $this->validatedRoles($roles);

        return DB::transaction(function () use ($personalProfileId, $roles): array {
            $profile = $this->lockProfile($personalProfileId);

            if ($profile->profile_completion_status !== 'incomplete' || $profile->role_selection_locked_at !== null) {
                throw ValidationException::withMessages([
                    'roles' => 'Initial role selections cannot be changed after profile completion.',
                ]);
            }

            $existingRoles = $profile->roleSelections()
                ->orderBy('role')
                ->pluck('role')
                ->all();

            if ($existingRoles === $roles) {
                return $roles;
            }

            $profile->roleSelections()->delete();
            $now = Carbon::now('UTC');

            foreach ($roles as $role) {
                $selection = new PersonalProfileRoleSelection;
                $selection->forceFill([
                    'personal_profile_id' => $profile->getKey(),
                    'role' => $role,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->save();
            }

            return $roles;
        });
    }

    public function hasValidInitialSelectionForCompletion(int $personalProfileId): bool
    {
        $this->requireActiveTransaction();
        $profile = $this->lockProfile($personalProfileId);

        return $profile->roleSelections()
            ->whereIn('role', self::SUPPORTED_ROLES)
            ->exists();
    }

    public function isEligibleForRoleProfile(int $personalProfileId, string $role): bool
    {
        if (! in_array($role, self::SUPPORTED_ROLES, true)) {
            return false;
        }

        $this->requireActiveTransaction();
        $profile = $this->lockProfile($personalProfileId);

        return $profile->profile_completion_status === 'complete'
            && $profile->roleSelections()->where('role', $role)->exists();
    }

    /** @param list<string> $roles @return list<string> */
    private function validatedRoles(array $roles): array
    {
        $validator = Validator::make(['roles' => array_values($roles)], [
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['required', 'string', 'in:patient,caregiver', 'distinct:strict'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $validated = array_values($validator->validated()['roles']);
        sort($validated, SORT_STRING);

        return $validated;
    }

    private function lockProfile(int $personalProfileId): PersonalProfile
    {
        return PersonalProfile::query()
            ->whereKey($personalProfileId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function requireActiveTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('This role-selection check must run inside a UserManagement transaction kept open through the caller operation.');
        }
    }
}
