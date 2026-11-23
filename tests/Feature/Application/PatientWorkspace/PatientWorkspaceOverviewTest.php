<?php

namespace Tests\Feature\Application\PatientWorkspace;

use App\Application\DashboardNavigation\DashboardNavigationContext;
use App\Modules\UserManagement\Data\PatientDirectoryEntry;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Tests\TestCase;

class PatientWorkspaceOverviewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $route = new Route(['GET'], '/patients/7/workspace', static fn (): Response => new Response());
        $route->name('patient-workspace.show');
        $route->bind(request());
        $route->setParameter('patientProfile', 7);
        request()->setRouteResolver(static fn (): Route => $route);
    }

    public function test_it_renders_only_the_capability_permitted_care_sections(): void
    {
        $content = $this->renderWorkspace(new DashboardNavigationContext(7, true, false, true));

        $this->assertStringContainsString('القراءات الصحية', $content);
        $this->assertStringContainsString('عرض القراءات الصحية المتاحة للملف.', $content);
        $this->assertStringContainsString(route('health-data.index', ['patientProfile' => 7]), $content);
        $this->assertStringNotContainsString(route('medication-management.index', ['patientProfile' => 7]), $content);
        $this->assertStringContainsString('الالتزام الدوائي', $content);
        $this->assertStringContainsString(route('medication-adherence.doses.index', ['patientProfile' => 7]), $content);
        $this->assertStringContainsString(route('usermanagement.patients.index'), $content);
    }

    public function test_it_renders_the_medication_destination_only_for_the_medication_capability(): void
    {
        $content = $this->renderWorkspace(new DashboardNavigationContext(7, false, true, false));

        $this->assertStringContainsString('إدارة الأدوية', $content);
        $this->assertStringContainsString('عرض الأدوية والخطط الدوائية المتاحة.', $content);
        $this->assertStringContainsString(route('medication-management.index', ['patientProfile' => 7]), $content);
        $this->assertStringNotContainsString(route('health-data.index', ['patientProfile' => 7]), $content);
        $this->assertStringNotContainsString(route('medication-adherence.doses.index', ['patientProfile' => 7]), $content);
    }

    public function test_it_renders_an_introductory_empty_state_without_clinical_links(): void
    {
        $content = $this->renderWorkspace(new DashboardNavigationContext(7, false, false, false));

        $this->assertStringContainsString('لا توجد خدمات رعاية متاحة حالياً', $content);
        $this->assertStringNotContainsString(route('health-data.index', ['patientProfile' => 7]), $content);
        $this->assertStringNotContainsString(route('medication-management.index', ['patientProfile' => 7]), $content);
        $this->assertStringNotContainsString(route('medication-adherence.doses.index', ['patientProfile' => 7]), $content);
    }

    private function renderWorkspace(DashboardNavigationContext $navigationContext): string
    {
        return view('patient-workspace.show', [
            'patient' => new PatientDirectoryEntry(7, 'PAT-7', 'Patient Name'),
            'patientProfileId' => 7,
            'navigationContext' => $navigationContext,
        ])->render();
    }
}
