<?php

namespace Tests\Feature\Modules\Intelligence;

use App\Models\User;
use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Mockery;
use Tests\TestCase;

class AssistantConversationBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private const PATIENT_ID = 42;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['*assistant/plan' => Http::response($this->ambiguousPlan(), 200)]);
        $this->app->instance(AuditRecorder::class, Mockery::mock(AuditRecorder::class));
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->postJson($this->url(), ['message' => 'ما آخر قراءة ضغط؟'])->assertUnauthorized();

        Http::assertNothingSent();
    }

    public function test_authorized_patient_reaches_planner_without_patient_identity(): void
    {
        $user = $this->completeUser();
        $this->actingAs($user);
        $this->bindAccess(self::PATIENT_ID, patientAccess: true);
        $healthQueries=[];
        DB::listen(static function (QueryExecuted $query) use (&$healthQueries): void {
            if (str_contains($query->sql,'blood_pressure_readings') || str_contains($query->sql,'blood_glucose_readings')) $healthQueries[]=$query->sql;
        });

        $response = $this->postJson($this->url(), ['message' => 'ما آخر قراءة ضغط؟']);

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('error_category', 'unsupported_input')
            ->assertJsonMissingPath('patient_id')
            ->assertJsonMissingPath('user_message');
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $response->json('request_id'),
        );
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/api/v2/assistant/plan')
            && ! array_key_exists('patient_id', $request->data())
            && ! array_key_exists('patient_profile_id', $request->data()));
        Http::assertSentCount(1);
        $this->assertSame([],$healthQueries,'Planner ambiguity must not trigger health-reading retrieval.');
    }

    public function test_caregiver_reaches_boundary_only_with_existing_health_view_permission(): void
    {
        $caregiver = $this->completeUser();
        $this->actingAs($caregiver);
        $this->bindAccess(self::PATIENT_ID, patientAccess: false, caregiverAccess: true);

        $this->postJson($this->url(), ['message' => 'كم قراءة سكر لدي؟'])->assertOk()->assertJsonPath('error_category', 'unsupported_input');
    }

    public function test_caregiver_with_a_supported_medication_permission_can_reach_the_planner(): void
    {
        $caregiver = $this->completeUser();
        $this->actingAs($caregiver);
        $this->bindAccess(self::PATIENT_ID, patientAccess: false, caregiverPermissions: [PermissionGroup::MedicationsManage]);

        $this->postJson($this->url(), ['message' => 'ما جدول دواء تجريبي؟'])
            ->assertOk()->assertJsonPath('error_category', 'unsupported_input');

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/api/v2/assistant/plan'));
    }

    public function test_unauthorized_caregiver_is_forbidden_before_boundary_response(): void
    {
        $caregiver = $this->completeUser();
        $this->actingAs($caregiver);
        $this->bindAccess(self::PATIENT_ID, patientAccess: false, caregiverAccess: false);

        $this->postJson($this->url(), ['message' => 'كم قراءة سكر لدي؟'])->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_request_body_cannot_override_patient_route_context(): void
    {
        $user = $this->completeUser();
        $this->actingAs($user);
        $authorizedPatientIds = [];
        $this->bindAccess(self::PATIENT_ID, patientAccess: true, authorizedPatientIds: $authorizedPatientIds);

        $this->postJson($this->url(), ['message' => 'ما آخر قراءة ضغط؟', 'patient_id' => 999])
            ->assertUnprocessable();

        $this->assertSame([self::PATIENT_ID], $authorizedPatientIds);
    }

    public function test_empty_malformed_non_arabic_and_oversized_messages_are_rejected(): void
    {
        $user = $this->completeUser();
        $this->actingAs($user);
        $authorizedPatientIds = [];
        $this->bindAccess(self::PATIENT_ID, patientAccess: true, authorizedPatientIds: $authorizedPatientIds);

        foreach ([
            ['message' => '   '],
            ['message' => 12],
            ['message' => str_repeat('س', 1001)],
            ['message' => 'What is my latest reading?'],
        ] as $payload) {
            $this->postJson($this->url(), $payload)->assertUnprocessable();
        }

        $this->assertSame(array_fill(0, 4, self::PATIENT_ID), $authorizedPatientIds);
        Http::assertNothingSent();
    }

    public function test_explicit_date_range_is_validated_and_bounded(): void
    {
        $user = $this->completeUser();
        $this->actingAs($user);
        $this->bindAccess(self::PATIENT_ID, patientAccess: true);
        $today = now('Asia/Aden')->toDateString();

        $this->postJson($this->url(), [
            'message' => 'ما آخر قراءة ضغط؟',
            'start_date' => now('Asia/Aden')->subDays(6)->toDateString(),
            'end_date' => $today,
        ])->assertOk()->assertJsonPath('error_category', 'unsupported_input');

        $this->postJson($this->url(), ['message' => 'ما آخر قراءة ضغط؟', 'start_date' => '2026-01-01'])
            ->assertUnprocessable();
        $this->postJson($this->url(), [
            'message' => 'ما آخر قراءة ضغط؟',
            'start_date' => now('Asia/Aden')->subDays(90)->toDateString(),
            'end_date' => $today,
        ])->assertUnprocessable();
        $this->postJson($this->url(), [
            'message' => 'ما آخر قراءة ضغط؟',
            'start_date' => $today,
            'end_date' => 'not-a-date',
        ])->assertUnprocessable();
        $this->postJson($this->url(), [
            'message' => 'ما آخر قراءة ضغط؟',
            'start_date' => '2026-02-30',
            'end_date' => $today,
        ])->assertUnprocessable();
        $this->postJson($this->url(), [
            'message' => 'ما آخر قراءة ضغط؟',
            'start_date' => $today,
            'end_date' => now('Asia/Aden')->addDay()->toDateString(),
        ])->assertUnprocessable();
    }

    public function test_account_and_profile_middleware_are_attached_to_the_route(): void
    {
        $route = Route::getRoutes()->getByName('api.v1.intelligence.assistant.conversation');

        $this->assertNotNull($route);
        $this->assertContains('api', $route->middleware());
        $this->assertContains('auth:sanctum', $route->middleware());
        $this->assertContains('account.active', $route->middleware());
        $this->assertContains('profile.complete', $route->middleware());
    }

    public function test_incomplete_profile_is_rejected_by_existing_middleware(): void
    {
        $user = User::factory()->create();
        PersonalProfile::query()->create([
            'user_id' => $user->id,
            'profile_completion_status' => 'incomplete',
        ]);
        $this->actingAs($user);

        $this->postJson($this->url(), ['message' => 'ما آخر قراءة ضغط؟'])
            ->assertForbidden()
            ->assertJsonPath('error', 'PROFILE_INCOMPLETE');
    }

    public function test_inactive_account_is_rejected_by_existing_middleware(): void
    {
        $user = $this->completeUser();
        $user->forceFill(['status' => 'inactive'])->save();
        $this->actingAs($user);

        $this->postJson($this->url(), ['message' => 'ما آخر قراءة ضغط؟'])->assertUnauthorized();
    }

    public function test_inactive_account_still_logs_out_of_the_web_session(): void
    {
        $user = $this->completeUser();
        $user->forceFill(['status' => 'inactive'])->save();
        Route::middleware(['web', 'auth', 'account.active'])
            ->get('/__test/inactive-account', static fn () => response('protected'))
            ->name('test.inactive-account');
        $this->actingAs($user);

        $this->get('/__test/inactive-account')->assertRedirect(route('identity.login'));

        $this->assertGuest();
    }

    private function completeUser(): User
    {
        $user = User::factory()->create();
        PersonalProfile::query()->create([
            'user_id' => $user->id,
            'profile_completion_status' => 'complete',
        ]);

        return $user;
    }

    private function ambiguousPlan(): array
    {
        return ['status'=>'ambiguous','plan_type'=>null,'query_type'=>null,'metric'=>null,'start_date'=>null,'end_date'=>null,'periods'=>[],'operations'=>[]];
    }

    private function bindAccess(
        int $patientId,
        bool $patientAccess,
        bool $caregiverAccess = false,
        ?array &$authorizedPatientIds = null,
        array $caregiverPermissions = [],
    ): PatientDataAccessContract {
        $access = Mockery::mock(PatientDataAccessContract::class);
        $access->shouldReceive('allowsPatientSelfAccess')
            ->with(Mockery::type(User::class), Mockery::type('int'))
            ->andReturnUsing(function (User $principal, int $requestedPatientId) use (&$authorizedPatientIds, $patientId, $patientAccess): bool {
                if ($authorizedPatientIds !== null) {
                    $authorizedPatientIds[] = $requestedPatientId;
                }

                return $requestedPatientId === $patientId && $patientAccess;
            });
        if (! $patientAccess) {
            $granted = $caregiverPermissions;
            if ($caregiverAccess) $granted[] = PermissionGroup::HealthDataView;
            foreach ([PermissionGroup::HealthDataView, PermissionGroup::MedicationsManage, PermissionGroup::MedicationAdherenceManage] as $permission) {
                $access->shouldReceive('allowsCaregiverPermission')
                    ->with(Mockery::type(User::class), Mockery::type('int'), $permission)
                    ->andReturnUsing(static fn (User $principal, int $requestedPatientId): bool =>
                        $requestedPatientId === $patientId && in_array($permission, $granted, true)
                    );
            }
        }
        $this->app->instance(PatientDataAccessContract::class, $access);

        return $access;
    }

    private function url(): string
    {
        return '/api/v1/patient-profiles/'.self::PATIENT_ID.'/assistant';
    }
}
