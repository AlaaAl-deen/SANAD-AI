<?php

namespace Tests\Feature\Application\PatientWorkspace;

use App\Application\PatientDirectory\PaginatedCaregiverPatientDirectoryEntries;
use App\Application\PatientDirectory\PatientDirectoryResult;
use App\Application\PatientWorkspace\PatientWorkspaceAccessComposer;
use App\Application\PatientWorkspace\PatientWorkspaceController;
use App\Application\DashboardNavigation\DashboardNavigationCapabilityPresenter;
use App\Modules\CareNetwork\Contracts\CareRelationshipAccessContract;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\UserManagement\Contracts\PatientDirectoryReadContract;
use App\Modules\UserManagement\Data\OwnedPatientDirectoryEntry;
use App\Modules\UserManagement\Data\PaginatedOwnedPatientDirectoryEntries;
use App\Modules\UserManagement\Data\PatientDirectoryEntry;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\ViewErrorBag;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class PatientWorkspaceEntryIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_workspace_route_is_constrained_and_existing_patient_detail_route_is_unchanged(): void
    {
        $workspace = app('router')->getRoutes()->getByName('patient-workspace.show');
        $detail = app('router')->getRoutes()->getByName('usermanagement.patients.show');

        $this->assertSame('patients/{patientProfile}/workspace', $workspace->uri());
        $this->assertSame('[0-9]+', $workspace->wheres['patientProfile']);
        $this->assertContains('auth', $workspace->gatherMiddleware());
        $this->assertContains('account.active', $workspace->gatherMiddleware());
        $this->assertContains('profile.complete', $workspace->gatherMiddleware());
        $this->assertSame('App\\Application\\PatientWorkspace\\PatientWorkspaceController@show', $workspace->getActionName());
        $this->assertSame('App\\Modules\\UserManagement\\Http\\Controllers\\PatientProfileController@show', $detail->getActionName());
    }

    public function test_owner_or_representative_workspace_access_renders_only_the_authorized_identity(): void
    {
        $patient = new PatientDirectoryEntry(7, 'PAT-7', 'Owner or representative patient');
        $view = $this->showWorkspace($this->composerFor($patient, false), 7);

        $this->assertInstanceOf(View::class, $view);
        $this->assertSame($patient, $view->getData()['patient']);
        $this->assertSame(7, $view->getData()['patientProfileId']);
    }

    public function test_active_caregiver_workspace_access_renders_only_the_authorized_identity(): void
    {
        $patient = new PatientDirectoryEntry(7, 'PAT-7', 'Caregiver patient');
        $view = $this->showWorkspace($this->composerFor($patient, true), 7);

        $this->assertInstanceOf(View::class, $view);
        $this->assertSame($patient, $view->getData()['patient']);
        $this->assertSame(7, $view->getData()['patientProfileId']);
    }

    public function test_unauthorized_or_missing_workspace_identity_returns_not_found(): void
    {
        foreach ([
            $this->composerFor(null, false),
            $this->composerFor(null, true),
        ] as $composer) {
            try {
                $this->showWorkspace($composer, 7);
                $this->fail('Expected inaccessible workspaces to return 404.');
            } catch (NotFoundHttpException $exception) {
                $this->assertSame(404, $exception->getStatusCode());
            }
        }
    }

    public function test_owned_and_caregiver_cards_link_to_the_workspace(): void
    {
        $principal = $this->principal();
        auth()->setUser($principal);
        $access = $this->createMock(PatientDataAccessContract::class);
        $access->expects($this->never())->method('allowsPatientSelfAccess');
        $access->expects($this->never())->method('allowsCaregiverPermission');
        $this->app->instance(PatientDataAccessContract::class, $access);
        $this->setRequestRoute('usermanagement.patients.index');

        $owned = new OwnedPatientDirectoryEntry(7, 'PAT-7', 'Owned patient', '1990-01-01', 'female', '2026-01-01');
        $caregiver = new PatientDirectoryEntry(8, 'PAT-8', 'Caregiver patient');
        $directory = new PatientDirectoryResult(
            new PaginatedOwnedPatientDirectoryEntries([$owned], 1, 1, 20, 1),
            new PaginatedCaregiverPatientDirectoryEntries([$caregiver], 1, 1, 20, 1),
        );

        $content = view('user-management::patients.index', [
            'directory' => $directory,
            'errors' => new ViewErrorBag,
        ])->render();

        $this->assertStringContainsString(route('patient-workspace.show', ['patientProfile' => 7]), $content);
        $this->assertStringContainsString(route('patient-workspace.show', ['patientProfile' => 8]), $content);
        $this->assertStringNotContainsString('href="'.route('usermanagement.patients.show', ['patientProfile' => 7]).'"', $content);
    }

    private function showWorkspace(PatientWorkspaceAccessComposer $composer, int $patientProfileId): View
    {
        $request = Request::create('/patients/'.$patientProfileId.'/workspace');
        $request->setUserResolver(fn (): Authenticatable => $this->principal());

        $access = $this->createStub(PatientDataAccessContract::class);

        return (new PatientWorkspaceController)->show(
            $request,
            $patientProfileId,
            $composer,
            new DashboardNavigationCapabilityPresenter($access),
        );
    }

    private function composerFor(?PatientDirectoryEntry $identity, bool $caregiver): PatientWorkspaceAccessComposer
    {
        $patients = $this->createStub(PatientDirectoryReadContract::class);
        $patients->method('workspaceIdentityForAccount')->willReturn($caregiver ? null : $identity);
        $patients->method('resolvePatientProfileIds')->willReturn($caregiver && $identity !== null ? [$identity] : []);
        $relationships = $this->createStub(CareRelationshipAccessContract::class);
        $relationships->method('hasActiveRelationship')->willReturn($caregiver);

        return new PatientWorkspaceAccessComposer($patients, $relationships);
    }

    private function setRequestRoute(string $name): void
    {
        $route = new Route(['GET'], '/patients', static fn (): Response => new Response());
        $route->name($name);
        $route->bind(request());
        request()->setRouteResolver(static fn (): Route => $route);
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
