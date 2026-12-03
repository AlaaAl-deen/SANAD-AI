<?php

namespace Tests\Feature\Modules\Intelligence;

use App\Models\User;
use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

final class GeneralHealthEducationFlowTest extends TestCase
{
    use RefreshDatabase;

    private const PATIENT_ID = 42;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.intelligence.base_url' => 'http://python.test:8001',
            'services.intelligence.api_key' => 'synthetic-test-service-key',
        ]);
        Http::preventStrayRequests();
        $this->app->instance(AuditRecorder::class, Mockery::mock(AuditRecorder::class));
        $this->bindPatientAccess(true);
    }

    public function test_education_generates_fact_free_answer_without_reading_or_ai03_calls(): void
    {
        $user = $this->completeUser();
        $this->actingAs($user);
        $this->fakeEducationTurn([
            'request_id' => '__from_request__', 'status' => 'completed', 'language' => 'ar',
            'facts' => [], 'explanation' => 'ضغط الدم هو قوة دفع الدم على جدران الشرايين.',
            'referenced_fact_ids' => [], 'error_category' => null,
        ]);
        $healthQueries = [];
        DB::listen(static function (QueryExecuted $query) use (&$healthQueries): void {
            if (str_contains($query->sql, 'blood_pressure_readings') || str_contains($query->sql, 'blood_glucose_readings')) {
                $healthQueries[] = $query->sql;
            }
        });

        $response = $this->postJson($this->url(), ['message' => 'ما هو ضغط الدم؟']);

        $response->assertOk()->assertJsonPath('status', 'completed')
            ->assertJsonPath('facts', [])->assertJsonPath('referenced_fact_ids', [])
            ->assertJsonMissingPath('conversation_context')
            ->assertJsonPath('explanation', 'ضغط الدم هو قوة دفع الدم على جدران الشرايين.');
        $this->assertSame([], $healthQueries);
        Http::assertSentCount(2);
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v2/assistant/plan')
            && ! array_key_exists('patient_id', $request->data())
            && ! array_key_exists('patient_profile_id', $request->data()));
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/assistant')
            && $request->data()['request_type'] === 'education'
            && $request->data()['facts'] === []
            && array_keys($request->data()) === ['request_id', 'request_type', 'language', 'question', 'facts']);
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/analytics'));
    }

    public function test_valid_normalized_question_is_used_only_for_fact_free_education_generation(): void
    {
        $this->actingAs($this->completeUser());
        $original = 'ما الفرق بين مرض السكري من النوع الأول والنوع الثاني؟';
        $normalized = 'ما الفرق بين السكري من النوع الأول والنوع الثاني؟';
        $this->fakeEducationTurn([
            'request_id' => '__from_request__', 'status' => 'completed', 'language' => 'ar',
            'facts' => [], 'explanation' => 'إجابة تعليمية عامة.',
            'referenced_fact_ids' => [], 'error_category' => null,
        ], ['status' => 'planned', 'plan_type' => 'education', 'normalized_question' => $normalized]);

        $response = $this->postJson($this->url(), ['message' => $original]);

        $response->assertOk()->assertJsonPath('status', 'completed')
            ->assertJsonPath('facts', [])->assertJsonPath('referenced_fact_ids', []);
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v2/assistant/plan')
            && $request->data()['question'] === $original);
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/assistant')
            && $request->data()['request_type'] === 'education'
            && $request->data()['question'] === $normalized
            && $request->data()['facts'] === []);
        Http::assertSentCount(2);
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/analytics'));
    }

    public function test_invalid_normalized_education_plan_fails_safely_without_generation_or_retrieval(): void
    {
        $this->actingAs($this->completeUser());
        $this->fakeEducationTurn([
            'request_id' => '__from_request__', 'status' => 'completed', 'language' => 'ar',
            'facts' => [], 'explanation' => 'يجب ألا تظهر.',
            'referenced_fact_ids' => [], 'error_category' => null,
        ], ['status' => 'planned', 'plan_type' => 'education', 'normalized_question' => " \t "]);
        $healthQueries = [];
        DB::listen(static function (QueryExecuted $query) use (&$healthQueries): void {
            if (str_contains($query->sql, 'blood_pressure_readings') || str_contains($query->sql, 'blood_glucose_readings')) {
                $healthQueries[] = $query->sql;
            }
        });

        $response = $this->postJson($this->url(), ['message' => 'ما هو ضغط الدم؟']);

        $response->assertOk()->assertJsonPath('status', 'error')->assertJsonPath('error_category', 'unavailable');
        $this->assertSame([], $healthQueries);
        Http::assertSentCount(1);
        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/assistant'));
    }

    public function test_standalone_greeting_returns_local_conversational_response_without_retrieval_or_generation(): void
    {
        $this->actingAs($this->completeUser());
        Http::fake(['*assistant/plan' => Http::response([
            'status' => 'planned', 'plan_type' => 'conversational',
            'conversational_response' => 'وعليكم السلام ورحمة الله وبركاته',
        ], 200)]);
        $healthQueries = [];
        DB::listen(static function (QueryExecuted $query) use (&$healthQueries): void {
            if (str_contains($query->sql, 'blood_pressure_readings') || str_contains($query->sql, 'blood_glucose_readings')) $healthQueries[] = $query->sql;
        });

        $response = $this->postJson($this->url(), ['message' => 'السلام عليكم']);

        $response->assertOk()->assertJsonPath('status', 'completed')
            ->assertJsonPath('explanation', 'وعليكم السلام ورحمة الله وبركاته')
            ->assertJsonPath('facts', [])->assertJsonPath('referenced_fact_ids', []);
        $this->assertSame([], $healthQueries);
        Http::assertSentCount(1);
        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/assistant'));
    }

    public function test_mixed_social_health_question_keeps_legacy_planning_path(): void
    {
        $this->actingAs($this->completeUser());
        Http::fake(['*assistant/plan' => Http::response($this->ambiguousPlan(), 200)]);

        $this->postJson($this->url(), ['message' => 'السلام عليكم، كم كان ضغطي أمس?'])
            ->assertOk()->assertJsonPath('error_category', 'unsupported_input');
        Http::assertSentCount(1);
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v2/assistant/plan')
            && $request->data()['question'] === 'السلام عليكم، كم كان ضغطي أمس?');
        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/assistant'));
    }

    public function test_malformed_conversational_plan_fails_safely_without_retrieval_or_generation(): void
    {
        $this->actingAs($this->completeUser());
        Http::fake(['*assistant/plan' => Http::response([
            'status' => 'planned', 'plan_type' => 'conversational',
        ], 200)]);
        $healthQueries = [];
        DB::listen(static function (QueryExecuted $query) use (&$healthQueries): void {
            if (str_contains($query->sql, 'blood_pressure_readings') || str_contains($query->sql, 'blood_glucose_readings')) $healthQueries[] = $query->sql;
        });

        $response = $this->postJson($this->url(), ['message' => 'السلام عليكم']);

        $response->assertOk()->assertJsonPath('status', 'error')->assertJsonPath('error_category', 'unavailable')
            ->assertJsonPath('explanation', null);
        $this->assertSame([], $healthQueries);
        Http::assertSentCount(1);
        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/assistant'));
    }

    public function test_education_response_failure_does_not_fall_through_to_retrieval_or_ai03(): void
    {
        $this->actingAs($this->completeUser());
        $this->fakeEducationTurn([
            'request_id' => '__from_request__', 'status' => 'error', 'language' => 'ar',
            'facts' => [], 'explanation' => null, 'referenced_fact_ids' => [], 'error_category' => 'unavailable',
        ]);
        $healthQueries = [];
        DB::listen(static function (QueryExecuted $query) use (&$healthQueries): void {
            if (str_contains($query->sql, 'blood_pressure_readings') || str_contains($query->sql, 'blood_glucose_readings')) {
                $healthQueries[] = $query->sql;
            }
        });

        $response = $this->postJson($this->url(), ['message' => 'ما الفرق بين السكري من النوع الأول والثاني؟']);

        $response->assertOk()->assertJsonPath('status', 'error')->assertJsonPath('error_category', 'unavailable');
        $this->assertSame([], $healthQueries, 'Education generation failure must not query glucose or blood-pressure readings.');
        Http::assertSentCount(2);
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/assistant')
            && $request->data()['request_type'] === 'education'
            && $request->data()['question'] === 'ما الفرق بين السكري من النوع الأول والثاني؟'
            && $request->data()['facts'] === []
            && array_keys($request->data()) === ['request_id', 'request_type', 'language', 'question', 'facts']);
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/analytics'));
    }

    public function test_invalid_education_response_fails_closed_without_fallback(): void
    {
        $this->actingAs($this->completeUser());
        $this->fakeEducationTurn([
            'request_id' => '__from_request__', 'status' => 'completed', 'language' => 'ar',
            'facts' => [['fact_id' => 'invalid']], 'explanation' => 'إجابة غير صالحة.',
            'referenced_fact_ids' => [], 'error_category' => null,
        ]);
        $healthQueries = [];
        DB::listen(static function (QueryExecuted $query) use (&$healthQueries): void {
            if (str_contains($query->sql, 'blood_pressure_readings') || str_contains($query->sql, 'blood_glucose_readings')) {
                $healthQueries[] = $query->sql;
            }
        });

        $response = $this->postJson($this->url(), ['message' => 'ما أهمية قياس ضغط الدم؟']);

        $response->assertOk()->assertJsonPath('status', 'error')->assertJsonPath('error_category', 'unavailable');
        $this->assertSame([], $healthQueries, 'Invalid education output must not query glucose or blood-pressure readings.');
        Http::assertSentCount(2);
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/assistant')
            && $request->data()['request_type'] === 'education'
            && $request->data()['facts'] === []
            && array_keys($request->data()) === ['request_id', 'request_type', 'language', 'question', 'facts']);
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/analytics'));
    }

    public function test_ambiguous_personal_status_question_clarifies_without_response_call_or_retrieval(): void
    {
        $this->actingAs($this->completeUser());
        Http::fake(['*assistant/plan' => Http::response($this->ambiguousPlan(), 200)]);
        $healthQueries = [];
        DB::listen(static function (QueryExecuted $query) use (&$healthQueries): void {
            if (str_contains($query->sql, 'blood_pressure_readings') || str_contains($query->sql, 'blood_glucose_readings')) {
                $healthQueries[] = $query->sql;
            }
        });

        $response = $this->postJson($this->url(), ['message' => 'هل ضغطي طبيعي؟']);

        $response->assertOk()->assertJsonPath('status', 'error')
            ->assertJsonPath('error_category', 'unsupported_input')
            ->assertJsonPath('message', 'ما الجانب الصحي الذي تريد تقييمه تحديدًا؟ يمكنك ذكر المؤشر أو القراءة المقصودة.');
        $this->assertSame([], $healthQueries);
        Http::assertSentCount(1);
    }

    public function test_broad_ambiguous_health_question_clarifies_before_retrieval_or_response_generation(): void
    {
        $this->actingAs($this->completeUser());
        Http::fake(['*assistant/plan' => Http::response($this->ambiguousPlan(), 200)]);
        $healthQueries = [];
        DB::listen(static function (QueryExecuted $query) use (&$healthQueries): void {
            if (str_contains($query->sql, 'blood_pressure_readings') || str_contains($query->sql, 'blood_glucose_readings')) {
                $healthQueries[] = $query->sql;
            }
        });

        $response = $this->postJson($this->url(), ['message' => 'هل تحسنت صحتي؟']);

        $response->assertOk()->assertJsonPath('status', 'error')
            ->assertJsonPath('error_category', 'unsupported_input')
            ->assertJsonPath('message', 'ما الجانب الصحي الذي تريد تقييمه تحديدًا؟ يمكنك ذكر المؤشر أو القراءة المقصودة.')
            ->assertJsonPath('facts', [])->assertJsonPath('referenced_fact_ids', [])
            ->assertJsonMissingPath('conversation_context');
        $this->assertSame([], $healthQueries, 'Ambiguous questions must not query health readings.');
        Http::assertSentCount(1);
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v2/assistant/plan')
            && ! array_key_exists('patient_id', $request->data())
            && ! array_key_exists('patient_profile_id', $request->data())
            && ! array_key_exists('facts', $request->data()));
        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/assistant')
            || str_contains($request->url(), '/analytics'));
    }

    public function test_explicit_metric_with_missing_period_asks_for_period_only_before_retrieval(): void
    {
        $this->actingAs($this->completeUser());
        Http::fake(['*assistant/plan' => Http::response($this->ambiguousPlan('period'), 200)]);
        $healthQueries = [];
        DB::listen(static function (QueryExecuted $query) use (&$healthQueries): void {
            if (str_contains($query->sql, 'blood_pressure_readings') || str_contains($query->sql, 'blood_glucose_readings')) {
                $healthQueries[] = $query->sql;
            }
        });

        $response = $this->postJson($this->url(), ['message' => 'كم أعلى قيمة لسكر الدم؟']);

        $response->assertOk()->assertJsonPath('status', 'error')
            ->assertJsonPath('error_category', 'unsupported_input')
            ->assertJsonPath('message', 'ما الفترة الزمنية التي تريد مراجعتها؟')
            ->assertJsonPath('facts', [])->assertJsonPath('referenced_fact_ids', []);
        $this->assertSame([], $healthQueries);
        Http::assertSentCount(1);
        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/assistant')
            || str_contains($request->url(), '/analytics'));
    }

    public function test_existing_patient_profile_authorization_still_blocks_before_planning(): void
    {
        $user = $this->completeUser();
        $this->bindPatientAccess(false);
        $this->actingAs($user);

        $this->postJson($this->url(), ['message' => 'ما هو ضغط الدم؟'])->assertForbidden();
        Http::assertNothingSent();
    }

    private function fakeEducationTurn(array $response, array $plan = ['status' => 'planned', 'plan_type' => 'education']): void
    {
        Http::fake(function (Request $request) use ($response, $plan) {
            if (str_ends_with($request->url(), '/api/v2/assistant/plan')) {
                return Http::response($plan, 200);
            }
            if (str_ends_with($request->url(), '/api/v1/assistant')) {
                $response['request_id'] = $request->data()['request_id'];
                return Http::response($response, 200);
            }
            return Http::response([], 500);
        });
    }

    private function ambiguousPlan(?string $clarificationTarget = null): array
    {
        return ['status'=>'ambiguous','plan_type'=>null,'query_type'=>null,'metric'=>null,'start_date'=>null,'end_date'=>null,'periods'=>[],'operations'=>[],
            ...($clarificationTarget === null ? [] : ['clarification_target'=>$clarificationTarget])];
    }

    private function completeUser(): User
    {
        $user = User::factory()->create();
        PersonalProfile::query()->create(['user_id' => $user->id, 'profile_completion_status' => 'complete']);
        return $user;
    }

    private function bindPatientAccess(bool $allowed): void
    {
        $access = Mockery::mock(PatientDataAccessContract::class);
        $access->shouldReceive('allowsPatientSelfAccess')->andReturn($allowed);
        if (! $allowed) $access->shouldReceive('allowsCaregiverPermission')->andReturn(false);
        $this->app->instance(PatientDataAccessContract::class, $access);
    }

    private function url(): string
    {
        return '/api/v1/patient-profiles/'.self::PATIENT_ID.'/assistant';
    }
}
