<?php

namespace Tests\Unit\Application\DashboardNavigation;

use App\Application\DashboardNavigation\DashboardNavigationCapabilityPresenter;
use App\Application\DashboardNavigation\DashboardNavigationContext;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use Illuminate\Contracts\Auth\Authenticatable;
use PHPUnit\Framework\TestCase;
use InvalidArgumentException;

class DashboardNavigationCapabilityPresenterTest extends TestCase
{
    public function test_missing_patient_context_returns_no_patient_capabilities_without_access_checks(): void
    {
        $access = $this->createMock(PatientDataAccessContract::class);
        $access->expects($this->never())->method('allowsPatientSelfAccess');
        $access->expects($this->never())->method('allowsCaregiverPermission');

        $context = (new DashboardNavigationCapabilityPresenter($access))->forPatientContext($this->principal(), null);

        $this->assertNull($context->patientProfileId);
        $this->assertFalse($context->canViewHealthData);
        $this->assertFalse($context->canViewMedications);
        $this->assertFalse($context->canViewAdherence);
    }

    public function test_invalid_or_non_positive_patient_context_returns_no_capabilities_without_access_checks(): void
    {
        foreach ([0, -1, '0', '-1', 'not-a-patient', 1.5, true, [], (string) PHP_INT_MAX.'0'] as $patientProfileId) {
            $access = $this->createMock(PatientDataAccessContract::class);
            $access->expects($this->never())->method('allowsPatientSelfAccess');
            $access->expects($this->never())->method('allowsCaregiverPermission');

            $context = (new DashboardNavigationCapabilityPresenter($access))->forPatientContext($this->principal(), $patientProfileId);

            $this->assertNull($context->patientProfileId);
            $this->assertFalse($context->canViewHealthData);
            $this->assertFalse($context->canViewMedications);
            $this->assertFalse($context->canViewAdherence);
        }
    }

    public function test_patient_self_access_grants_all_navigation_capabilities_without_caregiver_checks(): void
    {
        $principal = $this->principal();
        $access = $this->createMock(PatientDataAccessContract::class);
        $access->expects($this->once())->method('allowsPatientSelfAccess')
            ->with($this->identicalTo($principal), 42)->willReturn(true);
        $access->expects($this->never())->method('allowsCaregiverPermission');

        $context = (new DashboardNavigationCapabilityPresenter($access))->forPatientContext($principal, '42');

        $this->assertSame(42, $context->patientProfileId);
        $this->assertTrue($context->canViewHealthData);
        $this->assertTrue($context->canViewMedications);
        $this->assertTrue($context->canViewAdherence);
    }

    public function test_caregiver_with_all_permissions_receives_independent_capabilities(): void
    {
        $principal = $this->principal();
        $checkedPermissions = [];
        $access = $this->caregiverAccessMock($principal, 42, $checkedPermissions, [
            PermissionGroup::HealthDataView->value => true,
            PermissionGroup::MedicationsManage->value => true,
            PermissionGroup::MedicationAdherenceManage->value => true,
        ]);

        $context = (new DashboardNavigationCapabilityPresenter($access))->forPatientContext($principal, 42);

        $this->assertTrue($context->canViewHealthData);
        $this->assertTrue($context->canViewMedications);
        $this->assertTrue($context->canViewAdherence);
        $this->assertSame([
            PermissionGroup::HealthDataView,
            PermissionGroup::MedicationsManage,
            PermissionGroup::MedicationAdherenceManage,
        ], $checkedPermissions);
    }

    public function test_caregiver_with_only_health_data_permission_sees_only_health_data_navigation(): void
    {
        $principal = $this->principal();
        $checkedPermissions = [];
        $access = $this->caregiverAccessMock($principal, 42, $checkedPermissions, [
            PermissionGroup::HealthDataView->value => true,
            PermissionGroup::MedicationsManage->value => false,
            PermissionGroup::MedicationAdherenceManage->value => false,
        ]);

        $context = (new DashboardNavigationCapabilityPresenter($access))->forPatientContext($principal, 42);

        $this->assertTrue($context->canViewHealthData);
        $this->assertFalse($context->canViewMedications);
        $this->assertFalse($context->canViewAdherence);
    }

    public function test_caregiver_with_only_medications_permission_sees_only_medications_navigation(): void
    {
        $principal = $this->principal();
        $checkedPermissions = [];
        $access = $this->caregiverAccessMock($principal, 42, $checkedPermissions, [
            PermissionGroup::HealthDataView->value => false,
            PermissionGroup::MedicationsManage->value => true,
            PermissionGroup::MedicationAdherenceManage->value => false,
        ]);

        $context = (new DashboardNavigationCapabilityPresenter($access))->forPatientContext($principal, 42);

        $this->assertFalse($context->canViewHealthData);
        $this->assertTrue($context->canViewMedications);
        $this->assertFalse($context->canViewAdherence);
    }

    public function test_caregiver_with_only_adherence_permission_sees_only_adherence_navigation(): void
    {
        $principal = $this->principal();
        $checkedPermissions = [];
        $access = $this->caregiverAccessMock($principal, 42, $checkedPermissions, [
            PermissionGroup::HealthDataView->value => false,
            PermissionGroup::MedicationsManage->value => false,
            PermissionGroup::MedicationAdherenceManage->value => true,
        ]);

        $context = (new DashboardNavigationCapabilityPresenter($access))->forPatientContext($principal, 42);

        $this->assertFalse($context->canViewHealthData);
        $this->assertFalse($context->canViewMedications);
        $this->assertTrue($context->canViewAdherence);
    }

    public function test_null_patient_context_rejects_each_patient_specific_capability(): void
    {
        foreach ([
            [true, false, false],
            [false, true, false],
            [false, false, true],
        ] as [$canViewHealthData, $canViewMedications, $canViewAdherence]) {
            try {
                new DashboardNavigationContext(null, $canViewHealthData, $canViewMedications, $canViewAdherence);
                $this->fail('Expected null patient context with a capability to be rejected.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame('Patient-specific capabilities require a patient profile ID.', $exception->getMessage());
            }
        }
    }

    public function test_caregiver_with_no_permissions_receives_no_capabilities(): void
    {
        $principal = $this->principal();
        $checkedPermissions = [];
        $access = $this->caregiverAccessMock($principal, 42, $checkedPermissions, []);

        $context = (new DashboardNavigationCapabilityPresenter($access))->forPatientContext($principal, 42);

        $this->assertFalse($context->canViewHealthData);
        $this->assertFalse($context->canViewMedications);
        $this->assertFalse($context->canViewAdherence);
        $this->assertCount(3, $checkedPermissions);
    }

    public function test_authorized_representative_without_an_active_relationship_permission_receives_no_capabilities(): void
    {
        $principal = $this->principal();
        $checkedPermissions = [];
        $access = $this->caregiverAccessMock($principal, 42, $checkedPermissions, []);

        $context = (new DashboardNavigationCapabilityPresenter($access))->forPatientContext($principal, 42);

        $this->assertFalse($context->canViewHealthData);
        $this->assertFalse($context->canViewMedications);
        $this->assertFalse($context->canViewAdherence);
    }

    /** @param array<string, bool> $allowed */
    private function caregiverAccessMock(
        Authenticatable $principal,
        int $patientProfileId,
        array &$checkedPermissions,
        array $allowed,
    ): PatientDataAccessContract {
        $access = $this->createMock(PatientDataAccessContract::class);
        $access->expects($this->once())->method('allowsPatientSelfAccess')
            ->with($this->identicalTo($principal), $patientProfileId)->willReturn(false);
        $access->expects($this->exactly(3))->method('allowsCaregiverPermission')
            ->with($this->identicalTo($principal), $patientProfileId, $this->isInstanceOf(PermissionGroup::class))
            ->willReturnCallback(static function (Authenticatable $actualPrincipal, int $actualPatientProfileId, PermissionGroup $permission) use (&$checkedPermissions, $allowed): bool {
                $checkedPermissions[] = $permission;

                return $allowed[$permission->value] ?? false;
            });

        return $access;
    }

    private function principal(): Authenticatable
    {
        return new class implements Authenticatable
        {
            public function getAuthIdentifierName(): string
            {
                return 'id';
            }

            public function getAuthIdentifier(): int
            {
                return 1;
            }

            public function getAuthPasswordName(): string
            {
                return 'password';
            }

            public function getAuthPassword(): string
            {
                return '';
            }

            public function getRememberToken(): ?string
            {
                return null;
            }

            public function setRememberToken($value): void
            {
            }

            public function getRememberTokenName(): string
            {
                return 'remember_token';
            }
        };
    }
}
