<?php

namespace Tests\Feature\Application\PatientDirectory;

use App\Application\PatientDirectory\PatientDirectoryController;
use App\Modules\Identity\Http\Middleware\EnsureActiveAccount;
use App\Modules\CareNetwork\Contracts\ActiveLinkedPatientReferenceContract;
use App\Modules\CareNetwork\Data\ActiveLinkedPatientReference;
use App\Modules\CareNetwork\Data\PaginatedActiveLinkedPatientReferences;
use App\Modules\HealthData\Http\Controllers\HealthDataController;
use App\Modules\UserManagement\Contracts\PatientDirectoryReadContract;
use App\Modules\UserManagement\Data\OwnedPatientDirectoryEntry;
use App\Modules\UserManagement\Data\PaginatedOwnedPatientDirectoryEntries;
use App\Modules\UserManagement\Data\PatientDirectoryEntry;
use App\Modules\UserManagement\Http\Controllers\PatientProfileController;
use App\Modules\UserManagement\Http\Middleware\EnsureProfileCompletion;
use App\Models\User;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Support\Facades\Route;
use Mockery;
use Tests\TestCase;

class PatientDirectoryControllerTest extends TestCase
{
    public function test_patients_route_keeps_its_name_url_and_protected_middleware(): void
    {
        $route = Route::getRoutes()->getByName('usermanagement.patients.index');

        $this->assertNotNull($route);
        $this->assertSame('patients', $route->uri());
        $this->assertSame(url('/patients'), route('usermanagement.patients.index'));
        $this->assertSame('GET', $route->methods()[0]);
        $this->assertSame(PatientDirectoryController::class.'@index', $route->getActionName());
        $this->assertEqualsCanonicalizing(
            ['auth', 'account.active', 'profile.complete', 'throttle:patient-lookup'],
            array_values(array_intersect($route->gatherMiddleware(), ['auth', 'account.active', 'profile.complete', 'throttle:patient-lookup'])),
        );
    }

    public function test_controller_composes_both_sections_search_and_independent_pages_for_the_view(): void
    {
        $user = new User;
        $user->setAttribute('id', 7);
        $owned = new OwnedPatientDirectoryEntry(70, 'PAT-000070', 'Owned person', '1980-02-03', 'female', '2026-01-01');
        $candidateIds = range(1, 41);
        $resolved = array_map(
            static fn (int $id): PatientDirectoryEntry => new PatientDirectoryEntry($id, 'PAT-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT), 'Care person '.$id),
            $candidateIds,
        );

        $patients = Mockery::mock(PatientDirectoryReadContract::class);
        $patients->shouldReceive('paginateOwnedOrRepresentedForAccount')->once()->with(7, 'Alice', 3, 20)
            ->andReturn(new PaginatedOwnedPatientDirectoryEntries([$owned], 61, 3, 20, 4));
        $patients->shouldReceive('resolveCaregiverDirectoryEntries')->once()->with(7, $candidateIds)
            ->andReturn(array_reverse($resolved));
        $patients->shouldNotReceive('ownedOrRepresentedForAccount');
        $patients->shouldNotReceive('forPatientProfileIds');
        $patients->shouldNotReceive('resolvePatientProfileIds');

        $references = Mockery::mock(ActiveLinkedPatientReferenceContract::class);
        $references->shouldReceive('paginateForCaregiverAccount')->once()->with(7, 1, 100)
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
        $response = $this->actingAs($user)->get('/patients?q=Alice&page=3&caregiver_page=2');

        $response->assertOk()
            ->assertSee('ملفاتي والملفات التي أمثلها')
            ->assertSee('المرضى المرتبطون بي كمقدم رعاية')
            ->assertSee('Owned person')
            ->assertSee('PAT-000070')
            ->assertSee('Care person 21')
            ->assertSee('PAT-000021')
            ->assertDontSee(route('usermanagement.patients.show', ['patientProfile' => 21]), false)
            ->assertSee('name="caregiver_page" value="2"', false);

        $this->assertSame(['patientProfileId', 'patientNumber', 'fullName'], array_keys(get_object_vars($resolved[0])));
        preg_match('/<section class="patient-directory-section caregiver-directory-section".*?<\/section>/s', $response->getContent(), $caregiverSection);
        $this->assertNotEmpty($caregiverSection);
        $this->assertStringNotContainsString('تاريخ الميلاد', $caregiverSection[0]);
        $this->assertStringNotContainsString('الجنس', $caregiverSection[0]);
        $this->assertStringNotContainsString('عنوان', $caregiverSection[0]);
        $this->assertStringNotContainsString('بيانات صحية', $caregiverSection[0]);

        foreach ([
            ['q' => 'Alice', 'page' => 2, 'caregiver_page' => 2],
            ['q' => 'Alice', 'page' => 4, 'caregiver_page' => 2],
            ['q' => 'Alice', 'page' => 3, 'caregiver_page' => 1],
            ['q' => 'Alice', 'page' => 3, 'caregiver_page' => 3],
        ] as $query) {
            $response->assertSee(e(route('usermanagement.patients.index', $query)), false);
        }
        $response->assertSee(e(route('usermanagement.patients.index', ['caregiver_page' => 2])), false);
    }

    public function test_both_section_empty_states_render_when_both_sections_are_empty(): void
    {
        $user = new User;
        $user->setAttribute('id', 8);
        $patients = Mockery::mock(PatientDirectoryReadContract::class);
        $patients->shouldReceive('paginateOwnedOrRepresentedForAccount')->once()->with(8, null, 1, 20)
            ->andReturn(new PaginatedOwnedPatientDirectoryEntries([], 0, 1, 20, 1));
        $patients->shouldReceive('resolveCaregiverDirectoryEntries')->once()->with(8, [80])->andReturn([]);
        $references = Mockery::mock(ActiveLinkedPatientReferenceContract::class);
        $references->shouldReceive('paginateForCaregiverAccount')->once()->with(8, 1, 100)
            ->andReturn(new PaginatedActiveLinkedPatientReferences([new ActiveLinkedPatientReference(80)], 1, 1, 100, 1));
        $this->app->instance(PatientDirectoryReadContract::class, $patients);
        $this->app->instance(ActiveLinkedPatientReferenceContract::class, $references);

        $this->withoutMiddleware([Authenticate::class, EnsureActiveAccount::class, EnsureProfileCompletion::class]);
        $this->withoutVite();
        $response = $this->actingAs($user)->get('/patients');

        $response->assertOk()
            ->assertSee('لا توجد ملفات مرضى حتى الآن')
            ->assertSee('ستظهر هنا ملفات المرضى المتاحة لك عند إضافتها أو ربطها بحسابك.')
            ->assertSee('لا يوجد مرضى مرتبطون بك كمقدم رعاية حالياً');
    }

    public function test_search_empty_state_does_not_hide_caregiver_results(): void
    {
        $user = new User;
        $user->setAttribute('id', 9);
        $patients = Mockery::mock(PatientDirectoryReadContract::class);
        $patients->shouldReceive('paginateOwnedOrRepresentedForAccount')->once()->with(9, 'No match', 1, 20)
            ->andReturn(new PaginatedOwnedPatientDirectoryEntries([], 0, 1, 20, 1));
        $patients->shouldReceive('resolveCaregiverDirectoryEntries')->once()->with(9, [91])
            ->andReturn([new PatientDirectoryEntry(91, 'PAT-000091', 'Linked while searching')]);
        $references = Mockery::mock(ActiveLinkedPatientReferenceContract::class);
        $references->shouldReceive('paginateForCaregiverAccount')->once()->with(9, 1, 100)
            ->andReturn(new PaginatedActiveLinkedPatientReferences([new ActiveLinkedPatientReference(91)], 1, 1, 100, 1));
        $this->app->instance(PatientDirectoryReadContract::class, $patients);
        $this->app->instance(ActiveLinkedPatientReferenceContract::class, $references);

        $this->withoutMiddleware([Authenticate::class, EnsureActiveAccount::class, EnsureProfileCompletion::class]);
        $this->withoutVite();
        $this->actingAs($user)->get('/patients?q=No%20match')->assertOk()
            ->assertSee('لم يتم العثور على ملفات مطابقة لبحثك.')
            ->assertSee('Linked while searching')
            ->assertSee('PAT-000091');
    }

    public function test_patient_detail_and_health_data_routes_keep_their_existing_authorized_controllers(): void
    {
        $detail = Route::getRoutes()->getByName('usermanagement.patients.show');
        $healthData = Route::getRoutes()->getByName('health-data.index');

        $this->assertNotNull($detail);
        $this->assertSame(PatientProfileController::class.'@show', $detail->getActionName());
        $this->assertContains('auth', $detail->gatherMiddleware());
        $this->assertContains('account.active', $detail->gatherMiddleware());
        $this->assertContains('profile.complete', $detail->gatherMiddleware());
        $this->assertNotNull($healthData);
        $this->assertSame(HealthDataController::class.'@index', $healthData->getActionName());
        $this->assertContains('auth', $healthData->gatherMiddleware());
        $this->assertContains('account.active', $healthData->gatherMiddleware());
        $this->assertContains('profile.complete', $healthData->gatherMiddleware());
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
