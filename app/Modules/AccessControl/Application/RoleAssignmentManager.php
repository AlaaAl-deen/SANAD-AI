<?php

namespace App\Modules\AccessControl\Application;

use App\Modules\AccessControl\Events\AccessControlChanged;
use App\Modules\AccessControl\Models\Role;
use App\Modules\AccessControl\Permissions\ApprovedPermission;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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

        [$roleId, $addedPermissions, $removedPermissions, $roleAssigned] = DB::transaction(function () use ($accountId): array {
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

            $existingPermissionNames = DB::table('permissions')
                ->join('role_permissions', 'permissions.id', '=', 'role_permissions.permission_id')
                ->where('role_permissions.role_id', $roleId)
                ->pluck('permissions.name')->all();
            $hadAccountRole = DB::table('account_roles')
                ->where('user_id', $accountId)
                ->where('role_id', $roleId)
                ->exists();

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

            return [
                (int) $roleId,
                array_values(array_diff(ApprovedPermission::ALL, $existingPermissionNames)),
                array_values(array_diff($existingPermissionNames, ApprovedPermission::ALL)),
                ! $hadAccountRole,
            ];
        });

        foreach ($addedPermissions as $permission) {
            Event::dispatch(new AccessControlChanged('permission.assigned', 'role', $roleId, $this->actorId(), $permission));
        }
        foreach ($removedPermissions as $permission) {
            Event::dispatch(new AccessControlChanged('permission.removed', 'role', $roleId, $this->actorId(), $permission));
        }
        if ($roleAssigned) {
            Event::dispatch(new AccessControlChanged('role.assigned', 'user', $accountId, $this->actorId(), 'system_admin'));
        }
    }

    public function createRole(string $name): Role
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 100) {
            throw new InvalidArgumentException('A role name between 1 and 100 characters is required.');
        }

        $role = Role::query()->create(['name' => $name]);
        Event::dispatch(new AccessControlChanged('role.created', 'role', (int) $role->getKey(), $this->actorId()));

        return $role;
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
        Event::dispatch(new AccessControlChanged('permission.assigned', 'role', (int) Role::query()->where('name', $roleName)->value('id'), $this->actorId(), $permissionIdentifier));
    }

    public function removePermissionFromRole(string $roleName, string $permissionIdentifier): void
    {
        DB::transaction(function () use ($roleName, $permissionIdentifier): void {
            $roleId = Role::query()->where('name', $roleName)->value('id');
            $permissionId = DB::table('permissions')->where('name', $permissionIdentifier)->value('id');

            if ($roleId !== null && $permissionId !== null) {
                $removed = DB::table('role_permissions')
                    ->where('role_id', $roleId)
                    ->where('permission_id', $permissionId)
                    ->delete();
                if ($removed > 0) {
                    Event::dispatch(new AccessControlChanged('permission.removed', 'role', (int) $roleId, $this->actorId(), $permissionIdentifier));
                }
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
        Event::dispatch(new AccessControlChanged('role.assigned', 'user', $accountId, $this->actorId(), $roleName));
    }

    public function removeRoleFromAccount(Authenticatable $account, string $roleName): void
    {
        $accountId = $this->persistedAccountId($account);
        $roleId = Role::query()->where('name', $roleName)->value('id');

        if ($roleId !== null) {
            $removed = DB::table('account_roles')
                ->where('user_id', $accountId)
                ->where('role_id', $roleId)
                ->delete();
            if ($removed > 0) {
                Event::dispatch(new AccessControlChanged('role.removed', 'user', $accountId, $this->actorId(), $roleName));
            }
        }
    }

    private function actorId(): ?int
    {
        $id = Auth::id();

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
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
