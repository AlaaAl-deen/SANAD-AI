<?php

namespace App\Modules\AccessControl\Application;

use App\Modules\AccessControl\Models\Role;
use App\Modules\AccessControl\Permissions\ApprovedPermission;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Trusted application operations for assigning AccessControl definitions.
 * Do not expose these methods directly to public or self-service endpoints.
 */
class RoleAssignmentManager
{
    /**
     * Provision the one initial system administrator and synchronize its role
     * to the explicitly approved MVP permissions.
     */
    public function provisionInitialSystemAdministrator(Authenticatable $account): void
    {
        $accountId = $this->persistedAccountId($account);

        DB::transaction(function () use ($accountId): void {
            $now = now('UTC');
            DB::table('roles')->insertOrIgnore([
                'name' => 'system_admin',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $roleId = DB::table('roles')
                ->where('name', 'system_admin')
                ->lockForUpdate()
                ->value('id');

            if ($roleId === null) {
                throw new RuntimeException('The system administrator role could not be ensured.');
            }

            $existingAccountIds = DB::table('account_roles')
                ->where('role_id', $roleId)
                ->pluck('user_id');

            if ($existingAccountIds->contains(static fn ($existingId): bool => (int) $existingId !== $accountId)) {
                throw new RuntimeException('The initial system administrator has already been provisioned.');
            }

            DB::table('permissions')->insertOrIgnore(array_map(
                static fn (string $name): array => [
                    'name' => $name,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                ApprovedPermission::ALL,
            ));

            $permissionIds = DB::table('permissions')
                ->whereIn('name', ApprovedPermission::ALL)
                ->pluck('id');

            if ($permissionIds->count() !== count(ApprovedPermission::ALL)) {
                throw new RuntimeException('Approved permission definitions could not be ensured.');
            }

            DB::table('role_permissions')->where('role_id', $roleId)->delete();
            DB::table('role_permissions')->insert($permissionIds->map(
                static fn ($permissionId): array => [
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                ],
            )->all());

            DB::table('account_roles')->insertOrIgnore([
                'user_id' => $accountId,
                'role_id' => $roleId,
            ]);
        });
    }

    public function createRole(string $name): Role
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 100) {
            throw new InvalidArgumentException('A role name between 1 and 100 characters is required.');
        }

        return Role::query()->create(['name' => $name]);
    }

    public function assignPermissionToRole(string $roleName, string $permissionIdentifier): void
    {
        $roleName = trim($roleName);

        if (! ApprovedPermission::contains($permissionIdentifier)) {
            throw new InvalidArgumentException('The permission identifier is not approved.');
        }

        if ($permissionIdentifier === ApprovedPermission::AUDIT_HISTORY_VIEW && trim($roleName) !== 'system_admin') {
            throw new InvalidArgumentException('The audit history permission is reserved for the system administrator role.');
        }

        DB::transaction(function () use ($roleName, $permissionIdentifier): void {
            $role = Role::query()->where('name', $roleName)->firstOrFail();
            $permissionId = DB::table('permissions')
                ->where('name', $permissionIdentifier)
                ->value('id');

            if ($permissionId === null) {
                throw new InvalidArgumentException('The approved permission definition is unavailable.');
            }

            DB::table('role_permissions')->insertOrIgnore([
                'role_id' => $role->getKey(),
                'permission_id' => $permissionId,
            ]);
        });
    }

    public function removePermissionFromRole(string $roleName, string $permissionIdentifier): void
    {
        DB::transaction(function () use ($roleName, $permissionIdentifier): void {
            $roleId = Role::query()->where('name', $roleName)->value('id');
            $permissionId = DB::table('permissions')->where('name', $permissionIdentifier)->value('id');

            if ($roleId !== null && $permissionId !== null) {
                DB::table('role_permissions')
                    ->where('role_id', $roleId)
                    ->where('permission_id', $permissionId)
                    ->delete();
            }
        });
    }

    public function assignRoleToAccount(Authenticatable $account, string $roleName): void
    {
        $accountId = $this->persistedAccountId($account);

        DB::transaction(function () use ($accountId, $roleName): void {
            $roleId = Role::query()->where('name', $roleName)->value('id');

            if ($roleId === null) {
                throw new InvalidArgumentException('The role definition is unavailable.');
            }

            DB::table('account_roles')->insertOrIgnore([
                'user_id' => $accountId,
                'role_id' => $roleId,
            ]);
        });
    }

    public function removeRoleFromAccount(Authenticatable $account, string $roleName): void
    {
        $accountId = $this->persistedAccountId($account);
        $roleId = Role::query()->where('name', $roleName)->value('id');

        if ($roleId !== null) {
            DB::table('account_roles')
                ->where('user_id', $accountId)
                ->where('role_id', $roleId)
                ->delete();
        }
    }

    private function persistedAccountId(Authenticatable $account): int
    {
        $identifier = $account->getAuthIdentifier();

        if (! $account instanceof Model || ! $account->exists || ! is_numeric($identifier) || (int) $identifier < 1) {
            throw new InvalidArgumentException('A persisted account principal is required.');
        }

        return (int) $identifier;
    }
}
