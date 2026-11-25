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
        $this->assertStringContainsString('التحليلات الصحية', $content);
        $this->assertStringContainsString('name="period" value="7d"', $content);
        $this->assertStringContainsString('data-analytics-period-option="7d" aria-pressed="true"', $content);
        $this->assertStringContainsString('data-analytics-period-option="30d" aria-pressed="false"', $content);
        $this->assertStringContainsString('data-analytics-period-option="90d" aria-pressed="false"', $content);
        $this->assertStringContainsString('data-analytics-period-option="custom"', $content);
        $this->assertStringContainsString('name="start_date"', $content);
        $this->assertStringContainsString('name="end_date"', $content);
        $this->assertStringContainsString('data-analytics-custom-range hidden disabled', $content);
        $this->assertStringContainsString('name="timezone" value="Asia/Aden"', $content);
        $this->assertStringContainsString('data-analytics-timezone-value', $content);
        $this->assertStringNotContainsString('data-analytics-timezone-label', $content);
        $this->assertStringNotContainsString('المنطقة الزمنية للتحليل', $content);
        $this->assertStringContainsString('name="include_comparison"', $content);
        $this->assertStringContainsString('data-analytics-endpoint="'.route('api.v1.intelligence.analytics.analyze', ['patientProfile' => 7]).'"', $content);
        $this->assertStringContainsString('data-analytics-submit disabled aria-describedby="analytics-request-status"', $content);
        $this->assertStringContainsString('data-analytics-request-status role="status" aria-live="polite" hidden', $content);
        $this->assertStringContainsString('data-analytics-selection-error role="alert" aria-live="polite" hidden', $content);
        $this->assertStringNotContainsString('name="as_of"', $content);
        $this->assertStringNotContainsString('name="patient_id"', $content);
        $this->assertStringContainsString('لم يتم تحليل القراءات بعد', $content);
        $this->assertStringContainsString('اختر الفترة الزمنية المناسبة، ثم ابدأ التحليل للاطلاع على ملخص قراءاتك الصحية والمؤشرات الإحصائية.', $content);
        $this->assertStringContainsString('الملخص الذكي', $content);
        $this->assertStringContainsString('data-smart-summary-empty', $content);
        $this->assertStringContainsString('data-smart-summary-loading', $content);
        $this->assertStringContainsString('data-smart-summary-error', $content);
        $this->assertStringContainsString('data-analytics-results hidden', $content);
        $this->assertStringContainsString('ضغط الدم والنبض', $content);
        $this->assertStringContainsString('الضغط الانقباضي', $content);
        $this->assertStringContainsString('الضغط الانبساطي', $content);
        $this->assertStringContainsString('سكر الدم', $content);
        $this->assertStringContainsString('data-analytics-metric="summary.blood_pressure"', $content);
        $this->assertStringContainsString('data-analytics-metric="summary.blood_glucose"', $content);
        $this->assertStringContainsString('data-analytics-metric="blood_pressure.systolic.mean"', $content);
        $this->assertStringContainsString('data-analytics-metric="blood_glucose.by_context.fasting.mean"', $content);
        $this->assertStringContainsString('mmol/L', $content);
        $this->assertStringContainsString('data-analytics-chart="blood_pressure" role="img"', $content);
        $this->assertStringContainsString('data-analytics-chart="blood_glucose" role="img"', $content);
        $this->assertStringContainsString('data-analytics-chart-table="blood_pressure"', $content);
        $this->assertStringContainsString('data-analytics-chart-table="blood_glucose"', $content);
        $this->assertStringContainsString('data-analytics-trends', $content);
        $this->assertStringContainsString('data-analytics-quality-overview', $content);
        $this->assertStringContainsString('<summary>تفاصيل القراءات والتغطية</summary>', $content);
        $this->assertTrue(strpos($content, 'القراءات اليومية لضغط الدم') < strpos($content, 'مقارنة المؤشرات بالفترة السابقة'));
        $this->assertTrue(strpos($content, 'مقارنة المؤشرات بالفترة السابقة') < strpos($content, 'جودة البيانات'));
        $this->assertTrue(strpos($content, 'جودة البيانات') < strpos($content, 'الملخص الذكي'));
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
        $this->assertStringNotContainsString('التحليلات الصحية', $content);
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
