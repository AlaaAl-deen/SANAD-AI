<?php

namespace Tests\Unit\Modules\Intelligence;

use App\Modules\Intelligence\Services\AssistantServiceClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AssistantTurnPlanClientTest extends TestCase
{
    public function test_posts_question_only_to_additive_v2_planner_route(): void
    {
        $payload=['request_id'=>'b645fbe5-093d-4aab-ae4b-d680035f12ac','question'=>'متوسط السكر','context'=>['timezone'=>'Asia/Riyadh','as_of'=>'2026-11-30']];
        $plan=['status'=>'planned','plan_type'=>'analytics_operations','query_type'=>null,'metric'=>null,'start_date'=>null,'end_date'=>null,
            'periods'=>[['period_id'=>'p1','start_date'=>'2026-11-01','end_date'=>'2026-11-07']],
            'operations'=>[['operation_id'=>'op1','operation'=>'aggregate','metric'=>'blood_glucose','period_id'=>'p1']]];
        config(['services.intelligence.base_url'=>'http://python.test:8001','services.intelligence.api_key'=>'synthetic-test-service-key']);
        Http::preventStrayRequests(); Http::fake(['*'=>Http::response($plan,200)]);
        $this->assertSame($plan,app(AssistantServiceClient::class)->planTurn($payload));
        Http::assertSent(static fn(Request $request):bool => $request->url()==='http://python.test:8001/api/v2/assistant/plan'
            && $request->data()===$payload && $request->hasHeader('X-Service-API-Key','synthetic-test-service-key')
            && !array_key_exists('patient_id',$request->data()));
    }

    public function test_accepts_education_plan_with_valid_normalized_question_without_rewriting_it(): void
    {
        $normalized = '  ما العادات التي تساعد على المحافظة على ضغط دم صحي؟  ';
        $plan = ['status' => 'planned', 'plan_type' => 'education', 'normalized_question' => $normalized];
        $this->assertSame($plan, $this->planTurn($plan));
    }

    public function test_accepts_education_plan_without_optional_normalized_question(): void
    {
        $plan = ['status' => 'planned', 'plan_type' => 'education'];
        $this->assertSame($plan, $this->planTurn($plan));
    }

    public function test_accepts_normalized_question_at_1000_unicode_character_boundary(): void
    {
        $plan = ['status' => 'planned', 'plan_type' => 'education', 'normalized_question' => str_repeat('ع', 1000)];
        $this->assertSame($plan, $this->planTurn($plan));
    }

    #[DataProvider('invalidNormalizedEducationPlans')]
    public function test_rejects_invalid_normalized_education_plans(string $case, array $plan): void
    {
        try {
            $this->planTurn($plan);
            $this->fail("Expected invalid education plan case [{$case}] to be rejected.");
        } catch (\RuntimeException $exception) {
            $this->assertSame('Assistant service returned an invalid response.', $exception->getMessage());
        }
    }

    public static function invalidNormalizedEducationPlans(): iterable
    {
        yield 'over 1000 unicode characters' => ['overlong', ['status'=>'planned','plan_type'=>'education','normalized_question'=>str_repeat('ع',1001)]];
        yield 'whitespace only' => ['whitespace', ['status'=>'planned','plan_type'=>'education','normalized_question'=>" \t\n"]];
        yield 'empty string' => ['empty', ['status'=>'planned','plan_type'=>'education','normalized_question'=>'']];
        yield 'null value' => ['null', ['status'=>'planned','plan_type'=>'education','normalized_question'=>null]];
        yield 'non-string value' => ['non-string', ['status'=>'planned','plan_type'=>'education','normalized_question'=>['text']]];
        yield 'unknown education field' => ['unknown field', ['status'=>'planned','plan_type'=>'education','extra'=>'no']];
        yield 'conversational plan' => ['conversational', ['status'=>'planned','plan_type'=>'conversational','conversational_response'=>'مرحبًا','normalized_question'=>'سؤال']];
        yield 'analytics plan' => ['analytics', ['status'=>'planned','plan_type'=>'analytics_operations','query_type'=>null,'metric'=>null,'start_date'=>null,'end_date'=>null,'periods'=>[],'operations'=>[],'normalized_question'=>'سؤال']];
        yield 'ambiguous plan' => ['ambiguous', ['status'=>'ambiguous','plan_type'=>null,'query_type'=>null,'metric'=>null,'start_date'=>null,'end_date'=>null,'periods'=>[],'operations'=>[],'normalized_question'=>'سؤال']];
        yield 'unsupported plan' => ['unsupported', ['status'=>'unsupported','plan_type'=>null,'query_type'=>null,'metric'=>null,'start_date'=>null,'end_date'=>null,'periods'=>[],'operations'=>[],'normalized_question'=>'سؤال']];
    }

    private function planTurn(array $plan): array
    {
        config(['services.intelligence.base_url'=>'http://python.test:8001','services.intelligence.api_key'=>'synthetic-test-service-key']);
        Http::preventStrayRequests();
        Http::fake(['*'=>Http::response($plan,200)]);

        return app(AssistantServiceClient::class)->planTurn([
            'request_id'=>'b645fbe5-093d-4aab-ae4b-d680035f12ac',
            'question'=>'ما معنى السؤال؟',
            'context'=>['timezone'=>'Asia/Riyadh','as_of'=>'2026-11-30'],
        ]);
    }

    #[DataProvider('malformedConversationalPlans')]
    public function test_rejects_malformed_conversational_plans(array $plan): void
    {
        config(['services.intelligence.base_url'=>'http://python.test:8001','services.intelligence.api_key'=>'synthetic-test-service-key']);
        Http::preventStrayRequests(); Http::fake(['*'=>Http::response($plan,200)]);
        $this->expectException(\RuntimeException::class);
        app(AssistantServiceClient::class)->planTurn([
            'request_id'=>'b645fbe5-093d-4aab-ae4b-d680035f12ac',
            'question'=>'السلام عليكم',
            'context'=>['timezone'=>'Asia/Riyadh','as_of'=>'2026-11-30'],
        ]);
    }

    public static function malformedConversationalPlans(): iterable
    {
        yield 'missing response' => [['status'=>'planned','plan_type'=>'conversational']];
        yield 'empty response' => [['status'=>'planned','plan_type'=>'conversational','conversational_response'=>'']];
        yield 'whitespace response' => [['status'=>'planned','plan_type'=>'conversational','conversational_response'=>'   ']];
        yield 'oversized response' => [['status'=>'planned','plan_type'=>'conversational','conversational_response'=>str_repeat('x',501)]];
        yield 'unknown plan type' => [['status'=>'planned','plan_type'=>'unknown','conversational_response'=>'hello']];
        yield 'missing status' => [['plan_type'=>'conversational','conversational_response'=>'hello']];
        yield 'conversational mixed with retrieval fields' => [['status'=>'planned','plan_type'=>'conversational','conversational_response'=>'hello','query_type'=>'latest_reading']];
    }

}
