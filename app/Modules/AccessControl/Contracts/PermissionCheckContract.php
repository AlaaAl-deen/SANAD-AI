<?php

namespace App\Modules\AccessControl\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

interface PermissionCheckContract
{
    /**
     * Check a permission for the authenticated principal supplied by the
     * application context (for example, Request::user()). Never pass a
     * principal identifier taken from client input. Callers must retain the
     * normal authentication and Identity account-status middleware; this
     * permission decision does not replace either check.
     */
    public function allows(?Authenticatable $principal, string $permissionIdentifier): bool;
}
