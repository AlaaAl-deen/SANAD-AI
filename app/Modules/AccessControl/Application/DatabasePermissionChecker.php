<?php

namespace App\Modules\AccessControl\Application;

use App\Modules\AccessControl\Contracts\PermissionCheckContract;
use App\Modules\AccessControl\Permissions\ApprovedPermission;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class DatabasePermissionChecker implements PermissionCheckContract
{
    public function allows(?Authenticatable $principal, string $permissionIdentifier): bool
    {
        try {
            $accountId = $this->authenticatedPersistedAccountId($principal);

            if ($accountId === null || ! ApprovedPermission::contains($permissionIdentifier)) {
                return false;
            }

            return DB::table('permissions')
                ->join('role_permissions', 'permissions.id', '=', 'role_permissions.permission_id')
                ->join('account_roles', 'role_permissions.role_id', '=', 'account_roles.role_id')
                ->where('permissions.name', $permissionIdentifier)
                ->where('account_roles.user_id', $accountId)
                ->exists();
        } catch (Throwable $exception) {
            $this->logProviderFailure($permissionIdentifier, $exception);

            return false;
        }
    }

    private function authenticatedPersistedAccountId(?Authenticatable $principal): ?int
    {
        if (! $principal instanceof Model || ! $principal->exists) {
            return null;
        }

        $identifier = $principal->getAuthIdentifier();
        $authenticated = Auth::user();

        if (! is_numeric($identifier) || (int) $identifier < 1
            || ! $authenticated instanceof Model
            || ! $authenticated->exists
            || (string) $authenticated->getAuthIdentifier() !== (string) $identifier) {
            return null;
        }

        return (int) $identifier;
    }

    private function logProviderFailure(string $permissionIdentifier, Throwable $exception): void
    {
        try {
            Log::channel(config('audit.operations_channel', 'operations'))->error('accesscontrol.permission_check_failed', [
                'permission' => ApprovedPermission::contains($permissionIdentifier) ? $permissionIdentifier : 'unknown',
                'exception_class' => $exception::class,
            ]);
        } catch (Throwable) {
            // Permission-provider and diagnostics failures both remain denied.
        }
    }
}
