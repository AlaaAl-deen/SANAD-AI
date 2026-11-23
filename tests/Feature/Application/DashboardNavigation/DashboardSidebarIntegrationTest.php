<?php

namespace Tests\Feature\Application\DashboardNavigation;

use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DashboardSidebarIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    #[Test]
    public function it_uses_one_capability_context_for_desktop_and_mobile_clinical_navigation(): void
    {
        $principal = $this->principal();
        $access = $this->createMock(PatientDataAccessContract::class);
        $access->expects($this->once())->method('allowsPatientSelfAccess')
            ->with($this->identicalTo($principal), 42)->willReturn(true);
        $access->expects($this->never())->method('allowsCaregiverPermission');
        $this->app->instance(PatientDataAccessContract::class, $access);

        $content = $this->renderDashboard($principal, 'health-data.index', 42);

        foreach ([
            route('health-data.index', ['patientProfile' => 42]),
            route('medication-management.index', ['patientProfile' => 42]),
            route('medication-adherence.doses.index', ['patientProfile' => 42]),
        ] as $href) {
            $this->assertSame(2, substr_count($content, 'href="'.$href.'"'));
        }

        $this->assertSame(2, substr_count($content, 'aria-current="page"'));
        $this->assertStringNotContainsString('اختر ملفًا', $content);
    }

    #[Test]
    public function it_omits_clinical_navigation_without_patient_context_and_marks_only_home_active(): void
    {
        $principal = $this->principal();
        $access = $this->createMock(PatientDataAccessContract::class);
        $access->expects($this->never())->method('allowsPatientSelfAccess');
        $access->expects($this->never())->method('allowsCaregiverPermission');
        $this->app->instance(PatientDataAccessContract::class, $access);

        $content = $this->renderDashboard($principal, 'identity.home');

        $this->assertStringNotContainsString('القراءات الصحية', $content);
        $this->assertStringNotContainsString('إدارة الأدوية', $content);
        $this->assertStringNotContainsString('الالتزام الدوائي', $content);
        $this->assertSame(2, substr_count($content, 'aria-current="page"'));
    }

    private function renderDashboard(Authenticatable $principal, string $routeName, ?int $patientProfileId = null): string
    {
        auth()->setUser($principal);

        $route = new Route(['GET'], '/dashboard-navigation-test', static fn () => null);
        $route->name($routeName);
        $route->bind(request());
        if ($patientProfileId !== null) {
            $route->setParameter('patientProfile', $patientProfileId);
        }
        request()->setRouteResolver(static fn () => $route);

        return (string) $this->blade('<x-layouts.dashboard title="تنقل">المحتوى</x-layouts.dashboard>');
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
