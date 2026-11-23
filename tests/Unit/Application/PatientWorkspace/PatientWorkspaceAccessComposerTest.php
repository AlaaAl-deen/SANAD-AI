<?php

namespace Tests\Unit\Application\PatientWorkspace;

use App\Application\PatientWorkspace\PatientWorkspaceAccessComposer;
use App\Modules\CareNetwork\Contracts\CareRelationshipAccessContract;
use App\Modules\UserManagement\Contracts\PatientDirectoryReadContract;
use App\Modules\UserManagement\Data\PatientDirectoryEntry;
use Illuminate\Contracts\Auth\Authenticatable;
use PHPUnit\Framework\TestCase;

class PatientWorkspaceAccessComposerTest extends TestCase
{
    public function test_owner_or_representative_identity_is_returned_without_caregiver_check(): void
    {
        $entry = new PatientDirectoryEntry(7, 'PAT-7', 'Patient Name');
        $patients = $this->createMock(PatientDirectoryReadContract::class);
        $patients->expects($this->once())->method('workspaceIdentityForAccount')->with(11, 7)->willReturn($entry);
        $patients->expects($this->never())->method('resolvePatientProfileIds');
        $care = $this->createMock(CareRelationshipAccessContract::class);
        $care->expects($this->never())->method('hasActiveRelationship');

        $result = (new PatientWorkspaceAccessComposer($patients, $care))->forPatient($this->principal(), 7);

        $this->assertSame($entry, $result?->patient);
    }

    public function test_caregiver_identity_is_resolved_only_after_exact_active_relationship_check(): void
    {
        $entry = new PatientDirectoryEntry(7, 'PAT-7', 'Patient Name');
        $patients = $this->createMock(PatientDirectoryReadContract::class);
        $patients->expects($this->once())->method('workspaceIdentityForAccount')->with(11, 7)->willReturn(null);
        $patients->expects($this->once())->method('resolvePatientProfileIds')->with([7])->willReturn([$entry]);
        $care = $this->createMock(CareRelationshipAccessContract::class);
        $care->expects($this->once())->method('hasActiveRelationship')->with($this->isInstanceOf(Authenticatable::class), 7)->willReturn(true);

        $result = (new PatientWorkspaceAccessComposer($patients, $care))->forPatient($this->principal(), '007');

        $this->assertSame($entry, $result?->patient);
    }

    public function test_denied_caregiver_does_not_trigger_identity_resolution(): void
    {
        $patients = $this->createMock(PatientDirectoryReadContract::class);
        $patients->method('workspaceIdentityForAccount')->willReturn(null);
        $patients->expects($this->never())->method('resolvePatientProfileIds');
        $care = $this->createMock(CareRelationshipAccessContract::class);
        $care->expects($this->once())->method('hasActiveRelationship')->willReturn(false);

        $this->assertNull((new PatientWorkspaceAccessComposer($patients, $care))->forPatient($this->principal(), 7));
    }

    public function test_active_relationship_with_missing_identity_returns_no_workspace_identity(): void
    {
        $patients = $this->createMock(PatientDirectoryReadContract::class);
        $patients->method('workspaceIdentityForAccount')->willReturn(null);
        $patients->expects($this->once())->method('resolvePatientProfileIds')->with([7])->willReturn([]);
        $care = $this->createMock(CareRelationshipAccessContract::class);
        $care->expects($this->once())->method('hasActiveRelationship')->with($this->isInstanceOf(Authenticatable::class), 7)->willReturn(true);

        $this->assertNull((new PatientWorkspaceAccessComposer($patients, $care))->forPatient($this->principal(), 7));
    }

    public function test_invalid_patient_ids_are_denied_without_contract_calls(): void
    {
        foreach ([null, 0, -4, '0', '9223372036854775808', 1.2, true] as $invalidId) {
            $patients = $this->createMock(PatientDirectoryReadContract::class);
            $patients->expects($this->never())->method('workspaceIdentityForAccount');
            $care = $this->createMock(CareRelationshipAccessContract::class);
            $care->expects($this->never())->method('hasActiveRelationship');

            $this->assertNull((new PatientWorkspaceAccessComposer($patients, $care))->forPatient($this->principal(), $invalidId));
        }
    }

    private function principal(): Authenticatable
    {
        return new class implements Authenticatable
        {
            public function getAuthIdentifierName(): string { return 'id'; }
            public function getAuthIdentifier(): int { return 11; }
            public function getAuthPasswordName(): string { return 'password'; }
            public function getAuthPassword(): string { return ''; }
            public function getRememberToken(): ?string { return null; }
            public function setRememberToken($value): void {}
            public function getRememberTokenName(): string { return 'remember_token'; }
        };
    }
}
