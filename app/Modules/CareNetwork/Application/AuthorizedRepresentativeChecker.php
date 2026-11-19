<?php

namespace App\Modules\CareNetwork\Application;

use App\Modules\CareNetwork\Contracts\AuthorizedRepresentativeCheckContract;
use App\Modules\Identity\Contracts\ActiveAccountContract;
use App\Modules\UserManagement\Contracts\PatientAuthorizationProfileContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

final class AuthorizedRepresentativeChecker implements AuthorizedRepresentativeCheckContract
{
    public function __construct(
        private readonly ActiveAccountContract $accounts,
        private readonly PatientAuthorizationProfileContract $profiles,
    ) {}

    public function allows(Authenticatable $principal, int $patientProfileId): bool
    {
        if ($patientProfileId < 1
            || ! $principal instanceof Model
            || ! $principal->exists
            || ! $this->isCurrentPrincipal($principal)) {
            return false;
        }

        try {
            return $this->accounts->isActive($principal)
                && $this->profiles->currentAuthorizedRepresentativeAccountId($patientProfileId)
                    === (int) $principal->getAuthIdentifier();
        } catch (\Throwable) {
            return false;
        }
    }

    private function isCurrentPrincipal(Model $principal): bool
    {
        $current = Auth::user();

        return $current instanceof Model
            && $current->exists
            && (string) $current->getAuthIdentifier() === (string) $principal->getAuthIdentifier();
    }
}
