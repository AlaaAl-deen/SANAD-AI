<?php

namespace App\Application\PatientWorkspace;

use App\Modules\CareNetwork\Contracts\CareRelationshipAccessContract;
use App\Modules\UserManagement\Contracts\PatientDirectoryReadContract;
use Illuminate\Contracts\Auth\Authenticatable;

/** Composes module-owned workspace identity and relationship checks. */
final class PatientWorkspaceAccessComposer
{
    public function __construct(
        private readonly PatientDirectoryReadContract $patients,
        private readonly CareRelationshipAccessContract $careRelationships,
    ) {}

    public function forPatient(Authenticatable $principal, mixed $patientProfileId): ?PatientWorkspaceIdentity
    {
        $patientProfileId = $this->normalizePatientProfileId($patientProfileId);
        if ($patientProfileId === null) {
            return null;
        }

        $accountId = filter_var($principal->getAuthIdentifier(), FILTER_VALIDATE_INT);
        if ($accountId === false || $accountId < 1) {
            return null;
        }

        $identity = $this->patients->workspaceIdentityForAccount($accountId, $patientProfileId);
        if ($identity !== null) {
            return new PatientWorkspaceIdentity($identity);
        }

        if (! $this->careRelationships->hasActiveRelationship($principal, $patientProfileId)) {
            return null;
        }

        $identities = $this->patients->resolvePatientProfileIds([$patientProfileId]);
        if (! isset($identities[0]) || $identities[0]->patientProfileId !== $patientProfileId) {
            return null;
        }

        return new PatientWorkspaceIdentity($identities[0]);
    }

    private function normalizePatientProfileId(mixed $patientProfileId): ?int
    {
        if (is_int($patientProfileId)) {
            return $patientProfileId > 0 ? $patientProfileId : null;
        }

        if (! is_string($patientProfileId) || ! ctype_digit($patientProfileId)) {
            return null;
        }

        $normalized = ltrim($patientProfileId, '0');
        if ($normalized === '' || strlen($normalized) > strlen((string) PHP_INT_MAX)
            || (strlen($normalized) === strlen((string) PHP_INT_MAX) && strcmp($normalized, (string) PHP_INT_MAX) > 0)) {
            return null;
        }

        return (int) $normalized;
    }
}
