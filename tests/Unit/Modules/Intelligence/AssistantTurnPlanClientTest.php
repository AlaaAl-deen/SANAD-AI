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
