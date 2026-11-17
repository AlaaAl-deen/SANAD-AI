<?php

namespace App\Modules\UserManagement\Contracts;

interface InitialRoleSelectionContract
{
    /**
     * Replace the initial role set while the profile is incomplete.
     *
     * @param  list<string>  $roles  A non-empty, duplicate-free subset of patient/caregiver.
     * @return list<string> The persisted roles in stable order.
     */
    public function replaceForProfile(int $personalProfileId, array $roles): array;

    /**
     * Check completion eligibility while synchronizing on the profile row.
     *
     * The caller must hold the surrounding UserManagement database transaction
     * through its completion-state write and commit. This method locks the same
     * PersonalProfile row used by role replacement before reading selections.
     */
    public function hasValidInitialSelectionForCompletion(int $personalProfileId): bool;

    /**
     * Check role-profile eligibility inside its creation transaction.
     *
     * The caller must keep the surrounding transaction open through the role
     * profile insert. This method locks the PersonalProfile row before checking
     * completion state and the selected role.
     */
    public function isEligibleForRoleProfile(int $personalProfileId, string $role): bool;
}
