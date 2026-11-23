<?php

namespace Tests\Feature\Application\CareNetwork;

use App\Application\CareNetwork\CareNetworkDashboardController;
use App\Modules\CareNetwork\Contracts\ActiveLinkedPatientReferenceContract;
use App\Modules\CareNetwork\Data\ActiveLinkedPatientReference;
use App\Modules\CareNetwork\Data\PaginatedActiveLinkedPatientReferences;
use App\Modules\Identity\Http\Middleware\EnsureActiveAccount;
use App\Modules\UserManagement\Contracts\PatientDirectoryReadContract;
use App\Modules\UserManagement\Data\OwnedPatientDirectoryEntry;
use App\Modules\UserManagement\Data\PaginatedOwnedPatientDirectoryEntries;
use App\Modules\UserManagement\Data\PatientDirectoryEntry;
use App\Modules\UserManagement\Http\Middleware\EnsureProfileCompletion;
use App\Models\User;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Support\Facades\Route;
use Mockery;
use Tests\TestCase;

class CareNetworkDashboardControllerTest extends TestCase
{
    public function test_care_network_patients_route_keeps_its_identity_and_protected_middleware(): void
    {
        $route = Route::getRoutes()->getByName('care-network.patients.index');

        $this->assertNotNull($route);
        $this->assertSame('care-network/patients', $route->uri());
        $this->assertSame(url('/care-network/patients'), route('care-network.patients.index'));
        $this->assertSame('GET', $route->methods()[0]);
        $this->assertSame(CareNetworkDashboardController::class.'@index', $route->getActionName());
        $this->assertEqualsCanonicalizing(
            ['auth', 'account.active', 'profile.complete', 'throttle:patient-lookup'],
            array_values(array_intersect($route->gatherMiddleware(), ['auth', 'account.active', 'profile.complete', 'throttle:patient-lookup'])),
        );
    }

    public function test_landing_renders_independent_sections_with_composed_directory_results(): void
    {
        $user = new User;
        $user->setAttribute('id', 17);
        $owned = new OwnedPatientDirectoryEntry(70, 'PAT-000070', 'Owned patient', '1980-02-03', 'female', '2026-01-01');
        $candidateIds = range(1, 41);
        $resolved = array_map(
            static fn (int $id): PatientDirectoryEntry => new PatientDirectoryEntry($id, 'PAT-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT), 'Linked patient '.$id),
            $candidateIds,
        );

        $patients = Mockery::mock(PatientDirectoryReadContract::class);
        $patients->shouldReceive('paginateOwnedOrRepresentedForAccount')->once()->with(17, 'Dana', 3, 20)
            ->andReturn(new PaginatedOwnedPatientDirectoryEntries([$owned], 61, 3, 20, 4));
        $patients->shouldReceive('resolveCaregiverDirectoryEntries')->once()->with(17, $candidateIds)
            ->andReturn(array_reverse($resolved));

        $references = Mockery::mock(ActiveLinkedPatientReferenceContract::class);
        $references->shouldReceive('paginateForCaregiverAccount')->once()->with(17, 1, 100)
            ->andReturn(new PaginatedActiveLinkedPatientReferences(
                array_map(static fn (int $id): ActiveLinkedPatientReference => new ActiveLinkedPatientReference($id), $candidateIds),
                41,
                1,
                100,
                1,
            ));
        $references->shouldNotReceive('forCaregiverAccount');
        $this->app->instance(PatientDirectoryReadContract::class, $patients);
        $this->app->instance(ActiveLinkedPatientReferenceContract::class, $references);

        $this->withoutMiddleware([Authenticate::class, EnsureActiveAccount::class, EnsureProfileCompletion::class]);
        $this->withoutVite();
        $response = $this->actingAs($user)->get('/care-network/patients?q=Dana&page=3&caregiver_page=2');

        $response->assertOk()
            ->assertSee('ملفاتي والملفات التي أمثلها')
            ->assertSee('المرضى المرتبطون بي كمقدم رعاية')
            ->assertSee('Owned patient')
            ->assertSee('PAT-000070')
            ->assertSee('Linked patient 21')
            ->assertSee('PAT-000021')
            ->assertSee('إدارة الدعوات')
            ->assertSee('فتح مساحة المريض');

        foreach ([
            ['q' => 'Dana', 'page' => 2, 'caregiver_page' => 2],
            ['q' => 'Dana', 'page' => 4, 'caregiver_page' => 2],
            ['q' => 'Dana', 'page' => 3, 'caregiver_page' => 1],
            ['q' => 'Dana', 'page' => 3, 'caregiver_page' => 3],
        ] as $query) {
            $response->assertSee(e(route('care-network.patients.index', $query)), false);
        }

        $content = $response->getContent();
        preg_match('/<section class="care-network-directory-section" aria-labelledby="care-network-linked-heading">.*?<\/section>/s', $content, $caregiverSection);
        $this->assertNotEmpty($caregiverSection);
        $this->assertStringNotContainsString('تاريخ الميلاد', $caregiverSection[0]);
        $this->assertStringNotContainsString('الجنس', $caregiverSection[0]);
        $this->assertStringNotContainsString('بيانات صحية', $caregiverSection[0]);
        $this->assertStringNotContainsString('/care-network/patients/21/invitations', $caregiverSection[0]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
