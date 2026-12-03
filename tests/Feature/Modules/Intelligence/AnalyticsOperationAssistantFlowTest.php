<?php

namespace Tests\Feature\Modules\Intelligence;

use App\Models\User;
use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\HealthData\Models\BloodGlucoseReading;
use App\Modules\HealthData\Models\BloodPressureReading;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\Request;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

final class InterleavingDatabaseCacheStore extends DatabaseStore
{
    public int $concurrentAddEntries = 0;
    public int $concurrentMissReads = 0;

    public function add($key, $value, $seconds)
    {
        if (\Fiber::getCurrent() !== null && $this->concurrentAddEntries < 2) {
            $this->concurrentAddEntries++;
            \Fiber::suspend();
        }
        return parent::add($key,$value,$seconds);
    }

    public function get($key)
    {
        $value=parent::get($key);
        if (\Fiber::getCurrent() !== null && $value === null && $this->concurrentMissReads < 2) {
            $this->concurrentMissReads++;
            \Fiber::suspend();
        }
        return $value;
    }
}

final class AnalyticsOperationAssistantFlowTest extends TestCase
{
    use RefreshDatabase;

    private array $sent=[];
    private array $plan=[];
    private array $outcomes=[];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(AuditRecorder::class,Mockery::mock(AuditRecorder::class));
        config(['services.intelligence.base_url'=>'http://python.test:8001','services.intelligence.api_key'=>'synthetic-service-key']);
        Http::preventStrayRequests();
    }

    public function test_full_flow_reuses_one_reading_set_for_multiple_operations_and_resolves_extrema(): void
    {
        [$actor,$patient]=$this->patient(authorized:true);
        $this->reading($patient->id,$actor->id,'5.200','2025-01-02 08:00:00');
        $this->reading($patient->id,$actor->id,'6.100','2025-01-03 08:00:00');
        $periods=[['period_id'=>'p1','start_date'=>'2025-01-01','end_date'=>'2025-01-07']];
        $operations=[
            ['operation_id'=>'op_aggregate','operation'=>'aggregate','metric'=>'blood_glucose','period_id'=>'p1'],
            ['operation_id'=>'op_extrema','operation'=>'extrema','metric'=>'blood_glucose','period_id'=>'p1'],
        ];
        $this->fakeTurn($operations,$periods);

        $response=$this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',['message'=>'حلل قراءات السكر']);

        $response->assertOk()->assertJsonPath('status','completed')->assertJsonPath('result_metadata.analytics_status','completed')
            ->assertJsonPath('result_metadata.operations.0.operation_id','op_aggregate')
            ->assertJsonPath('facts.0.fact_type','analytics_operation')
            ->assertJsonPath('facts.1.value.data.glucose_minimum.source_reading.value','5.200');
        $this->assertSame(3,count($this->sent));
        $planCall=$this->sent[0]; $analyticsCall=$this->sent[1]; $assistantCall=$this->sent[2];
        $this->assertSame('/api/v2/assistant/plan',$this->path($planCall['url']));
        $this->assertSame('/api/v2/analytics',$this->path($analyticsCall['url']));
        $this->assertSame('/api/v1/assistant',$this->path($assistantCall['url']));
        $payload=$analyticsCall['data'];
        $this->assertCount(1,$payload['reading_sets']);
        $this->assertCount(2,$payload['operations']);
        $sourceRefs=array_column($payload['reading_sets'][0]['blood_glucose_readings'],'source_ref');
        $this->assertCount(2,$sourceRefs); $this->assertCount(2,array_unique($sourceRefs));
        foreach($sourceRefs as $sourceRef) $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{16,128}$/',$sourceRef);
        $encoded=json_encode([$payload,$assistantCall['data']],JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('patient_id',$encoded);
        $this->assertStringNotContainsString('source_ref',json_encode($assistantCall['data']['facts'][1]['value']['data'],JSON_THROW_ON_ERROR));
        $this->assertArrayNotHasKey('id',$payload['reading_sets'][0]['blood_glucose_readings'][0]);
    }

    public function test_personal_glucose_maximum_uses_v2_extrema_instead_of_generic_ambiguity(): void
    {
        CarbonImmutable::setTestNow(new CarbonImmutable('2025-01-07T12:00:00Z'));
        try {
            [$actor,$patient]=$this->patient(true);
            $this->reading($patient->id,$actor->id,'5.200','2025-01-03 08:00:00');
            $periods=[['period_id'=>'blood_glucose_requested_period','start_date'=>'2025-01-01','end_date'=>'2025-01-07']];
            $operations=[['operation_id'=>'blood_glucose_maximum_requested_period','operation'=>'extrema',
                'metric'=>'blood_glucose','period_id'=>'blood_glucose_requested_period']];
            $this->fakeTurn($operations,$periods);

            $response=$this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
                'message'=>'ما أعلى قراءة سكر عندي خلال هذا الشهر؟','timezone'=>'Asia/Aden',
            ]);

            $response->assertOk()->assertJsonPath('status','completed')
                ->assertJsonPath('result_metadata.operations.0.operation_id','blood_glucose_maximum_requested_period')
                ->assertJsonPath('facts.0.value.operation','extrema')
                ->assertJsonPath('facts.0.value.metric','blood_glucose')
                ->assertJsonPath('facts.0.value.periods.0.start_date','2025-01-01')
                ->assertJsonPath('facts.0.value.periods.0.end_date','2025-01-07');
            $this->assertSame('/api/v2/analytics',$this->path($this->sent[1]['url']));
            $this->assertSame(['extrema'],array_column($this->sent[1]['data']['operations'],'operation'));
            $this->assertSame('blood_glucose', $this->sent[1]['data']['operations'][0]['metric']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_pairwise_comparison_is_sent_as_one_v2_operation(): void
    {
        [$actor,$patient]=$this->patient(true);
        $periods=[['period_id'=>'base','start_date'=>'2024-12-01','end_date'=>'2024-12-07'],['period_id'=>'current','start_date'=>'2024-12-08','end_date'=>'2024-12-14']];
        $operations=[['operation_id'=>'op_compare','operation'=>'comparison','metric'=>'blood_glucose','baseline_period_id'=>'base','comparison_period_id'=>'current']];
        $this->fakeTurn($operations,$periods);
        $response=$this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',['message'=>'قارن بين الفترتين']);
        $response->assertOk()->assertJsonPath('status','completed')->assertJsonPath('facts.0.value.operation','comparison');
        $this->assertSame('/api/v2/analytics',$this->path($this->sent[1]['url']));
        $this->assertCount(2,$this->sent[1]['data']['reading_sets']);
    }

    public function test_partial_month_plan_preserves_local_inclusive_boundaries_in_v2_request(): void
    {
        CarbonImmutable::setTestNow(new CarbonImmutable('2026-12-03T12:00:00Z'));
        try {
            [$actor,$patient]=$this->patient(true);
            $this->pressureReading($patient->id,$actor->id,118,76,68,'2026-10-31 20:59:59'); // before Nov 1 local
            $this->pressureReading($patient->id,$actor->id,120,80,70,'2026-10-31 21:00:00'); // Nov 1 local start
            $this->pressureReading($patient->id,$actor->id,125,82,71,'2026-11-08 09:00:00');
            $this->pressureReading($patient->id,$actor->id,130,84,72,'2026-11-15 20:59:59'); // Nov 15 local end included
            $this->pressureReading($patient->id,$actor->id,140,90,75,'2026-11-15 21:00:00'); // Nov 16 local start excluded

            $periods=[['period_id'=>'november_first_half','start_date'=>'2026-11-01','end_date'=>'2026-11-15']];
            $operations=[['operation_id'=>'bp_first_half_average','operation'=>'aggregate','metric'=>'blood_pressure','period_id'=>'november_first_half']];
            $this->fakeTurn($operations,$periods);
            $this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
                'message'=>'ما متوسط ضغط الدم خلال الفترة من 1 إلى 15 نوفمبر 2026؟','timezone'=>'Asia/Aden',
            ])->assertOk()->assertJsonPath('status','completed');

            $analytics=$this->sent[1]['data'];
            $this->assertSame(['start_utc'=>'2026-10-31T21:00:00.000000Z','end_utc'=>'2026-11-15T21:00:00.000000Z'],
                $analytics['periods'][0]['window']);
            $this->assertSame(['2026-10-31T21:00:00.000000Z','2026-11-08T09:00:00.000000Z','2026-11-15T20:59:59.000000Z'],
                array_column($analytics['reading_sets'][0]['blood_pressure_readings'],'measured_at'));
            $this->assertSame('aggregate',$analytics['operations'][0]['operation']);
            $this->assertSame('blood_pressure',$analytics['operations'][0]['metric']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_explicit_partial_month_comparison_keeps_two_independent_blood_pressure_periods(): void
    {
        CarbonImmutable::setTestNow(new CarbonImmutable('2026-12-03T12:00:00Z'));
        try {
            [$actor,$patient]=$this->patient(true);
            $this->pressureReading($patient->id,$actor->id,118,76,68,'2026-10-31 20:59:59');
            $this->pressureReading($patient->id,$actor->id,120,80,70,'2026-10-31 21:00:00');
            $this->pressureReading($patient->id,$actor->id,122,81,71,'2026-11-08 09:00:00');
            $this->pressureReading($patient->id,$actor->id,125,82,72,'2026-11-15 20:59:59');
            $this->pressureReading($patient->id,$actor->id,128,84,73,'2026-11-15 21:00:00');
            $this->pressureReading($patient->id,$actor->id,130,85,74,'2026-11-23 09:00:00');
            $this->pressureReading($patient->id,$actor->id,135,88,75,'2026-11-30 20:59:59');
            $this->pressureReading($patient->id,$actor->id,140,90,76,'2026-11-30 21:00:00');

            $periods=[
                ['period_id'=>'baseline_period','start_date'=>'2026-11-01','end_date'=>'2026-11-15'],
                ['period_id'=>'comparison_period','start_date'=>'2026-11-16','end_date'=>'2026-11-30'],
            ];
            $operations=[['operation_id'=>'period_comparison','operation'=>'comparison','metric'=>'blood_pressure',
                'baseline_period_id'=>'baseline_period','comparison_period_id'=>'comparison_period']];
            $this->fakeTurn($operations,$periods);
            $this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
                'message'=>'قارن متوسط ضغط الدم بين الفترة من 1 إلى 15 نوفمبر والفترة من 16 إلى 30 نوفمبر 2026.',
                'timezone'=>'Asia/Aden',
            ])->assertOk()->assertJsonPath('status','completed')
                ->assertJsonPath('facts.0.value.operation','comparison')
                ->assertJsonPath('facts.0.value.periods.0.start_date','2026-11-01')
                ->assertJsonPath('facts.0.value.periods.0.end_date','2026-11-15')
                ->assertJsonPath('facts.0.value.periods.1.start_date','2026-11-16')
                ->assertJsonPath('facts.0.value.periods.1.end_date','2026-11-30');

            $analytics=$this->sent[1]['data'];
            $windows=collect($analytics['periods'])->keyBy('period_id');
            $this->assertSame(['start_utc'=>'2026-10-31T21:00:00.000000Z','end_utc'=>'2026-11-15T21:00:00.000000Z'],
                $windows['baseline_period']['window']);
            $this->assertSame(['start_utc'=>'2026-11-15T21:00:00.000000Z','end_utc'=>'2026-11-30T21:00:00.000000Z'],
                $windows['comparison_period']['window']);
            $this->assertSame(['2026-10-31T21:00:00.000000Z','2026-11-08T09:00:00.000000Z','2026-11-15T20:59:59.000000Z'],
                array_column($analytics['reading_sets'][0]['blood_pressure_readings'],'measured_at'));
            $this->assertSame(['2026-11-15T21:00:00.000000Z','2026-11-23T09:00:00.000000Z','2026-11-30T20:59:59.000000Z'],
                array_column($analytics['reading_sets'][1]['blood_pressure_readings'],'measured_at'));
            $this->assertSame('baseline_period',$analytics['operations'][0]['baseline_period_id']);
            $this->assertSame('comparison_period',$analytics['operations'][0]['comparison_period_id']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_seven_day_glucose_average_uses_one_turn_as_of_and_only_authorized_half_open_readings(): void
    {
        CarbonImmutable::setTestNow(new CarbonImmutable('2026-11-30T09:30:00Z'));
        try {
            [$actor,$patient]=$this->patient(true);
            $this->reading($patient->id,$actor->id,'5.100','2026-11-23 21:00:00'); // included start boundary
            $this->reading($patient->id,$actor->id,'5.300','2026-11-30 09:29:59'); // before as_of
            $this->reading($patient->id,$actor->id,'8.900','2026-11-30 09:30:00'); // excluded effective end
            $this->reading($patient->id,$actor->id,'9.900','2026-11-23 20:59:59'); // outside start

            $otherActor=User::factory()->create();
            $otherProfile=PersonalProfile::query()->create(['user_id'=>$otherActor->id,'full_name'=>'Other synthetic','date_of_birth'=>'1980-01-01','gender'=>'female','profile_completion_status'=>'complete']);
            $otherPatient=PatientProfile::query()->create(['personal_profile_id'=>$otherProfile->id,'patient_number'=>'O'.str_pad((string)$otherActor->id,7,'0',STR_PAD_LEFT),'created_by_user_id'=>$otherActor->id]);
            $this->reading($otherPatient->id,$otherActor->id,'19.900','2026-11-29 08:00:00');

            $periods=[['period_id'=>'glucose_last_7_days','start_date'=>'2026-11-24','end_date'=>'2026-11-30']];
            $operations=[['operation_id'=>'glucose_average_last_7_days','operation'=>'aggregate','metric'=>'blood_glucose','period_id'=>'glucose_last_7_days']];
            $this->fakeTurn($operations,$periods);
            $response=$this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
                'message'=>'ما متوسط مستوى السكر لدي خلال آخر سبعة أيام؟',
            ]);

            $response->assertOk()->assertJsonPath('status','completed')
                ->assertJsonPath('result_metadata.operations.0.operation_id','glucose_average_last_7_days');
            $planRequest=$this->sent[0]['data'];
            $analyticsRequest=$this->sent[1]['data'];
            $this->assertSame('2026-11-30',$planRequest['context']['as_of']);
            $this->assertSame('2026-11-30T09:30:00.000000Z',$analyticsRequest['as_of']);
            $this->assertSame(['start_utc'=>'2026-11-23T21:00:00.000000Z','end_utc'=>'2026-11-30T21:00:00.000000Z'],$analyticsRequest['periods'][0]['window']);
            $this->assertSame([5.1,5.3],array_map('floatval',array_column($analyticsRequest['reading_sets'][0]['blood_glucose_readings'],'value')));
            $this->assertSame('aggregate',$analyticsRequest['operations'][0]['operation']);
            $this->assertSame('blood_glucose',$analyticsRequest['operations'][0]['metric']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_follow_up_resolves_only_the_prior_validated_glucose_average_and_replans_comparison(): void
    {
        $this->useAtomicContextCache();
        CarbonImmutable::setTestNow(new CarbonImmutable('2026-11-30T09:30:00Z'));
        try {
            [$actor,$patient]=$this->patient(true);
            $this->reading($patient->id,$actor->id,'5.200','2026-11-29 08:00:00');
            $this->fakeTurn(
                [['operation_id'=>'glucose_average_last_7_days','operation'=>'aggregate','metric'=>'blood_glucose','period_id'=>'glucose_last_7_days']],
                [['period_id'=>'glucose_last_7_days','start_date'=>'2026-11-24','end_date'=>'2026-11-30']],
            );
            $first=$this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
                'message'=>'ما متوسط مستوى السكر لدي خلال آخر سبعة أيام؟',
            ])->assertOk()->assertJsonPath('status','completed');
            $token=$first->json('conversation_context');
            $this->assertIsString($token);
            $tokenPayload=json_decode(base64_decode(strtr(explode('.', $token)[0],'-_','+/')),true,8,JSON_THROW_ON_ERROR);
            $this->assertSame(['v','ref','scope','nonce','exp'],array_keys($tokenPayload));
            $this->assertSame('blood_glucose_average',$tokenPayload['ref']);
            $this->assertArrayNotHasKey('patient_id',$tokenPayload);
            $this->assertArrayNotHasKey('user_id',$tokenPayload);

            $periods=[
                ['period_id'=>'glucose_previous_week','start_date'=>'2026-11-21','end_date'=>'2026-11-23'],
                ['period_id'=>'glucose_current_week','start_date'=>'2026-11-28','end_date'=>'2026-11-30'],
            ];
            $operations=[['operation_id'=>'glucose_weekly_comparison','operation'=>'comparison','metric'=>'blood_glucose',
                'baseline_period_id'=>'glucose_previous_week','comparison_period_id'=>'glucose_current_week']];
            $this->fakeTurn($operations,$periods);
            $this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
                'message'=>'قارنها بالأسبوع الماضي.','context_token'=>$token,
            ])->assertOk()->assertJsonPath('result_metadata.operations.0.operation_id','glucose_weekly_comparison');

            $callsAfterFirstUse=count($this->sent);
            $this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
                'message'=>'قارنها بالأسبوع الماضي.','context_token'=>$token,
            ])->assertOk()->assertJsonPath('status','error')->assertJsonPath('error_category','unsupported_input');
            $this->assertCount($callsAfterFirstUse,$this->sent);

            $planCall=collect($this->sent)->first(fn (array $call) => $this->path($call['url'])==='/api/v2/assistant/plan')['data'];
            $analyticsCall=collect($this->sent)->first(fn (array $call) => $this->path($call['url'])==='/api/v2/analytics')['data'];
            $this->assertSame('blood_glucose_average',$planCall['context']['follow_up_reference']);
            $this->assertArrayNotHasKey('context_token',$planCall);
            $this->assertArrayNotHasKey('conversation_history',$planCall);
            $this->assertSame('comparison',$analyticsCall['operations'][0]['operation']);
            $this->assertSame('2026-11-30T09:30:00.000000Z',$analyticsCall['as_of']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_follow_up_without_context_clarifies_before_planning_or_reading_retrieval(): void
    {
        [$actor,$patient]=$this->patient(true);
        $queries=[]; DB::listen(static function(QueryExecuted $query) use (&$queries):void {
            if(str_contains($query->sql,'blood_glucose_readings')||str_contains($query->sql,'blood_pressure_readings')) $queries[]=$query->sql;
        });
        $this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
            'message'=>'قارنها بالأسبوع الماضي.',
        ])->assertOk()->assertJsonPath('status','error')
            ->assertJsonPath('error_category','unsupported_input')
            ->assertJsonPath('message','ما المؤشر الصحي الذي تريد مقارنته بالأسبوع الماضي؟ اسأل أولاً عن تحليل محدد ثم أعد طلب المقارنة.');
        Http::assertNothingSent();
        $this->assertSame([],$queries);
    }

    public function test_follow_up_context_is_bound_to_the_current_patient(): void
    {
        $this->useAtomicContextCache();
        [$actor,$patient]=$this->patient(true);
        [$otherActor,$otherPatient]=$this->patient(true);
        $context=app(\App\Modules\Intelligence\Application\AssistantConversationContext::class);
        $token=$context->issue($actor,$patient->id);
        $this->assertNull($context->resolve($token,$actor,$patient->id+1));
        $this->assertNull($context->resolve($token,$otherActor,$patient->id));

        $this->actingAs($otherActor)->postJson('/api/v1/patient-profiles/'.$otherPatient->id.'/assistant',[
            'message'=>'قارنها بالأسبوع الماضي.','context_token'=>$token,
        ])->assertOk()->assertJsonPath('status','error')->assertJsonPath('error_category','unsupported_input');
        Http::assertNothingSent();
    }

    public function test_expired_follow_up_context_is_cleared_and_does_not_retrieve_readings(): void
    {
        $this->useAtomicContextCache();
        [$actor,$patient]=$this->patient(true);
        CarbonImmutable::setTestNow(new CarbonImmutable('2026-11-30T09:00:00Z'));
        try {
            $token=app(\App\Modules\Intelligence\Application\AssistantConversationContext::class)->issue($actor,$patient->id);
            CarbonImmutable::setTestNow(new CarbonImmutable('2026-11-30T09:16:00Z'));
            $this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
                'message'=>'قارنها بالأسبوع الماضي.','context_token'=>$token,
            ])->assertOk()->assertJsonPath('status','error')->assertJsonPath('error_category','unsupported_input');
            Http::assertNothingSent();
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_cache_add_allows_only_one_concurrent_consumer_of_a_context_nonce(): void
    {
        $this->useAtomicContextCache();
        [$actor,$patient]=$this->patient(true);
        CarbonImmutable::setTestNow(new CarbonImmutable('2026-11-30T09:00:00Z'));
        try {
            $context=app(\App\Modules\Intelligence\Application\AssistantConversationContext::class);
            $token=$context->issue($actor,$patient->id);
            CarbonImmutable::setTestNow(new CarbonImmutable('2026-11-30T09:14:58.500000Z'));
            $cacheConfig=config('cache.stores.database');
            $store=new InterleavingDatabaseCacheStore(
                DB::connection($cacheConfig['connection'] ?? null),$cacheConfig['table'],config('cache.prefix'),
                $cacheConfig['lock_table'] ?? 'cache_locks',
            );
            $repository=new Repository($store);
            Cache::shouldReceive('store')->twice()->andReturn($repository);

            // Both consumers enter the real DatabaseStore::add path, then
            // rendezvous after its absence read so the unique insert is contested.
            $first=new \Fiber(fn () => $context->resolve($token,$actor,$patient->id));
            $second=new \Fiber(fn () => $context->resolve($token,$actor,$patient->id));
            $first->start();
            $second->start();
            $this->assertTrue($first->isSuspended());
            $this->assertTrue($second->isSuspended());
            $this->assertSame(2,$store->concurrentAddEntries);
            $first->resume();
            $second->resume();
            $this->assertTrue($first->isSuspended());
            $this->assertTrue($second->isSuspended());
            $this->assertSame(2,$store->concurrentMissReads);
            $first->resume();
            $second->resume();

            $this->assertSame('blood_glucose_average',$first->getReturn());
            $this->assertNull($second->getReturn());
            $tokenPayload=json_decode(base64_decode(strtr(explode('.', $token)[0],'-_','+/')),true,8,JSON_THROW_ON_ERROR);
            $this->assertLessThanOrEqual($tokenPayload['exp'],(int)DB::table('cache')->max('expiration'));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_unusable_average_outcomes_never_issue_follow_up_context(): void
    {
        $this->useAtomicContextCache();
        CarbonImmutable::setTestNow(new CarbonImmutable('2026-11-30T09:30:00Z'));
        try {
            [$actor,$patient]=$this->patient(true);
            $operations=[['operation_id'=>'glucose_average_last_7_days','operation'=>'aggregate','metric'=>'blood_glucose','period_id'=>'glucose_last_7_days']];
            $periods=[['period_id'=>'glucose_last_7_days','start_date'=>'2026-11-24','end_date'=>'2026-11-30']];
            foreach (['no_data','insufficient_data','failed','unsupported'] as $outcome) {
                $this->reading($patient->id,$actor->id,'5.200','2026-11-29 08:00:00');
                $this->fakeTurn($operations,$periods,[$outcome]);
                $this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
                    'message'=>'ما متوسط مستوى السكر لدي خلال آخر سبعة أيام؟',
                ])->assertOk()->assertJsonMissingPath('conversation_context')
                    ->assertJsonPath('result_metadata.operations.0.status',$outcome);
            }
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_tampered_context_token_is_rejected_before_planning(): void
    {
        $this->useAtomicContextCache();
        [$actor,$patient]=$this->patient(true);
        $context=app(\App\Modules\Intelligence\Application\AssistantConversationContext::class);
        $token=$context->issue($actor,$patient->id);
        [$payload,$signature]=explode('.',$token,2);
        $signature[0]=$signature[0]==='0'?'1':'0';
        $this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
            'message'=>'قارنها بالأسبوع الماضي.','context_token'=>$payload.'.'.$signature,
        ])->assertOk()->assertJsonPath('status','error')->assertJsonPath('error_category','unsupported_input');
        Http::assertNothingSent();
    }

    public function test_cache_failure_fails_closed_without_resolving_context(): void
    {
        $this->useAtomicContextCache();
        [$actor,$patient]=$this->patient(true);
        $context=app(\App\Modules\Intelligence\Application\AssistantConversationContext::class);
        $token=$context->issue($actor,$patient->id);
        Cache::shouldReceive('store')->once()->andThrow(new \RuntimeException('cache unavailable'));
        $this->assertNull($context->resolve($token,$actor,$patient->id));
    }

    public function test_only_consistent_usable_average_facts_establish_follow_up_context(): void
    {
        $service=(new \ReflectionClass(\App\Modules\Intelligence\Application\AssistantConversationApplicationService::class))
            ->newInstanceWithoutConstructor();
        $method=(new \ReflectionClass($service))->getMethod('canEstablishGlucoseAverageContext');
        $plan=[
            'periods'=>[['period_id'=>'glucose_last_7_days','start_date'=>'2026-11-24','end_date'=>'2026-11-30']],
            'operations'=>[['operation_id'=>'glucose_average_last_7_days','operation'=>'aggregate','metric'=>'blood_glucose','period_id'=>'glucose_last_7_days']],
        ];
        $fact=['fact_type'=>'analytics_operation','value'=>[
            'kind'=>'analytics_operation','operation_id'=>'glucose_average_last_7_days','operation'=>'aggregate',
            'metric'=>'blood_glucose','status'=>'completed','periods'=>[['period_id'=>'glucose_last_7_days','start_date'=>'2026-11-24','end_date'=>'2026-11-30']],
            'data'=>['kind'=>'aggregate','metric'=>'blood_glucose','period_id'=>'glucose_last_7_days','unit'=>'mmol/L','reading_count'=>2,
                'glucose'=>['reading_count'=>2,'mean'=>'5.20','minimum'=>'4.80','maximum'=>'5.60']],
            'error_code'=>null,
        ]];
        $built=['analytics_status'=>'completed','operations'=>[['operation_id'=>'glucose_average_last_7_days','status'=>'completed']], 'facts'=>[$fact]];
        $this->assertTrue($method->invoke($service,$plan,$built,['status'=>'completed']));

        $partial=$built;
        $partial['analytics_status']='partial';
        $partial['operations'][0]['status']='partial';
        $partial['facts'][0]['value']['status']='partial';
        $this->assertTrue($method->invoke($service,$plan,$partial,['status'=>'completed']));

        $overallCompletedWithPartialOperation=$partial;
        $overallCompletedWithPartialOperation['analytics_status']='completed';
        $this->assertFalse($method->invoke($service,$plan,$overallCompletedWithPartialOperation,['status'=>'completed']));
        $overallPartialWithCompletedOperation=$built;
        $overallPartialWithCompletedOperation['analytics_status']='partial';
        $this->assertFalse($method->invoke($service,$plan,$overallPartialWithCompletedOperation,['status'=>'completed']));

        $unusablePartial=$partial;
        $unusablePartial['facts'][0]['value']['data']['glucose']['mean']='99.00';
        $this->assertFalse($method->invoke($service,$plan,$unusablePartial,['status'=>'completed']));

        foreach ([
            static function (array &$b): void { $b['operations'][0]['status']='no_data'; $b['facts'][0]['value']['status']='no_data'; },
            static function (array &$b): void { $b['operations'][0]['status']='insufficient_data'; $b['facts'][0]['value']['status']='insufficient_data'; },
            static function (array &$b): void { $b['operations'][0]['status']='failed'; $b['facts'][0]['value']['status']='failed'; },
            static function (array &$b): void { $b['operations'][0]['status']='unsupported'; $b['facts'][0]['value']['status']='unsupported'; },
            static function (array &$b): void { $b['facts'][0]['value']['data']['period_id']='different_period'; },
            static function (array &$b): void { $b['facts'][0]['value']['data']['glucose']['mean']='99.00'; },
            static function (array &$b): void { $b['facts'][0]['value']['operation_id']='different_operation'; },
        ] as $corrupt) {
            $candidate=$built;
            $corrupt($candidate);
            $this->assertFalse($method->invoke($service,$plan,$candidate,['status'=>'completed']));
        }
    }

    private function useAtomicContextCache(): void
    {
        config(['cache.default'=>'database']);
    }

    public function test_compound_glucose_request_runs_three_operations_over_one_authorized_reading_set(): void
    {
        CarbonImmutable::setTestNow(new CarbonImmutable('2026-11-30T09:30:00Z'));
        try {
            [$actor,$patient]=$this->patient(true);
            $this->reading($patient->id,$actor->id,'5.200','2026-11-23 21:00:00');
            $this->reading($patient->id,$actor->id,'6.100','2026-11-29 08:00:00');
            $this->reading($patient->id,$actor->id,'8.900','2026-11-30 09:30:00'); // excluded at turn as_of
            $otherActor=User::factory()->create();
            $otherProfile=PersonalProfile::query()->create(['user_id'=>$otherActor->id,'full_name'=>'Other synthetic','date_of_birth'=>'1980-01-01','gender'=>'female','profile_completion_status'=>'complete']);
            $otherPatient=PatientProfile::query()->create(['personal_profile_id'=>$otherProfile->id,'patient_number'=>'O'.str_pad((string)$otherActor->id,7,'0',STR_PAD_LEFT),'created_by_user_id'=>$otherActor->id]);
            $this->reading($otherPatient->id,$otherActor->id,'19.900','2026-11-29 08:00:00');

            $periods=[['period_id'=>'glucose_last_7_days','start_date'=>'2026-11-24','end_date'=>'2026-11-30']];
            $operations=[
                ['operation_id'=>'glucose_average_last_7_days','operation'=>'aggregate','metric'=>'blood_glucose','period_id'=>'glucose_last_7_days'],
                ['operation_id'=>'glucose_maximum_last_7_days','operation'=>'extrema','metric'=>'blood_glucose','period_id'=>'glucose_last_7_days'],
                ['operation_id'=>'glucose_missing_days_last_7_days','operation'=>'missing_days','metric'=>'blood_glucose','period_id'=>'glucose_last_7_days'],
            ];
            $this->fakeTurn($operations,$periods);
            $compoundResponse=$this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
                'message'=>'أريد معرفة متوسط مستوى السكر لدي، وأعلى قراءة، والأيام التي لم أسجل فيها قراءات خلال آخر سبعة أيام.',
            ]);
            $compoundResponse->assertOk()->assertJsonPath('status','completed')->assertJsonMissingPath('conversation_context')
                ->assertJsonPath('result_metadata.operations.0.operation_id','glucose_average_last_7_days')
                ->assertJsonPath('result_metadata.operations.1.operation_id','glucose_maximum_last_7_days')
                ->assertJsonPath('result_metadata.operations.2.operation_id','glucose_missing_days_last_7_days')
                ->assertJsonPath('facts.0.value.operation_id','glucose_average_last_7_days')
                ->assertJsonPath('facts.0.value.data.glucose.mean','5.20')
                ->assertJsonPath('facts.1.value.operation_id','glucose_maximum_last_7_days')
                ->assertJsonPath('facts.1.value.operation','extrema')
                ->assertJsonPath('facts.1.value.data.glucose_maximum.source_reading.value','5.200')
                ->assertJsonPath('facts.2.value.operation_id','glucose_missing_days_last_7_days')
                ->assertJsonPath('facts.2.value.operation','missing_days');

            $planRequest=$this->sent[0]['data']; $analyticsRequest=$this->sent[1]['data'];
            $this->assertSame('2026-11-30',$planRequest['context']['as_of']);
            $this->assertSame('Asia/Aden',$planRequest['context']['timezone']);
            $this->assertSame('2026-11-30T09:30:00.000000Z',$analyticsRequest['as_of']);
            $this->assertCount(1,$analyticsRequest['reading_sets']);
            $this->assertSame(['aggregate','extrema','missing_days'],array_column($analyticsRequest['operations'],'operation'));
            $this->assertSame(['glucose_last_7_days','glucose_last_7_days','glucose_last_7_days'],array_column($analyticsRequest['operations'],'period_id'));
            $this->assertSame(['start_utc'=>'2026-11-23T21:00:00.000000Z','end_utc'=>'2026-11-30T21:00:00.000000Z'],$analyticsRequest['periods'][0]['window']);
            $this->assertSame(['5.200','6.100'],array_column($analyticsRequest['reading_sets'][0]['blood_glucose_readings'],'value'));
            $this->assertArrayNotHasKey('id',$analyticsRequest['reading_sets'][0]['blood_glucose_readings'][0]);
            $this->assertStringNotContainsString('patient_id',json_encode($analyticsRequest,JSON_THROW_ON_ERROR));
            $this->assertStringNotContainsString('source_ref',json_encode($this->sent[2]['data'],JSON_THROW_ON_ERROR));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_blood_pressure_seven_day_summary_sends_one_authorized_half_open_aggregate(): void
    {
        CarbonImmutable::setTestNow(new CarbonImmutable('2026-11-30T09:30:00Z'));
        try {
            [$actor,$patient]=$this->patient(true);
            $this->pressureReading($patient->id,$actor->id,120,80,72,'2026-11-23 21:00:00'); // start included
            $this->pressureReading($patient->id,$actor->id,130,85,null,'2026-11-30 09:29:59'); // pulse absent
            $this->pressureReading($patient->id,$actor->id,190,110,99,'2026-11-30 09:30:00'); // effective end excluded
            $otherActor=User::factory()->create();
            $otherProfile=PersonalProfile::query()->create(['user_id'=>$otherActor->id,'full_name'=>'Other synthetic','date_of_birth'=>'1980-01-01','gender'=>'female','profile_completion_status'=>'complete']);
            $otherPatient=PatientProfile::query()->create(['personal_profile_id'=>$otherProfile->id,'patient_number'=>'O'.str_pad((string)$otherActor->id,7,'0',STR_PAD_LEFT),'created_by_user_id'=>$otherActor->id]);
            $this->pressureReading($otherPatient->id,$otherActor->id,180,100,90,'2026-11-29 08:00:00');

            $periods=[['period_id'=>'blood_pressure_last_7_days','start_date'=>'2026-11-24','end_date'=>'2026-11-30']];
            $operations=[['operation_id'=>'blood_pressure_summary_last_7_days','operation'=>'aggregate','metric'=>'blood_pressure','period_id'=>'blood_pressure_last_7_days']];
            $this->fakeTurn($operations,$periods);
            $this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
                'message'=>'كيف كان ضغط الدم لدي خلال آخر سبعة أيام؟',
            ])->assertOk()->assertJsonPath('status','completed')
                ->assertJsonPath('result_metadata.operations.0.operation_id','blood_pressure_summary_last_7_days')
                ->assertJsonPath('facts.0.value.operation','aggregate')
                ->assertJsonPath('facts.0.value.metric','blood_pressure');

            $planRequest=$this->sent[0]['data']; $analyticsRequest=$this->sent[1]['data'];
            $this->assertSame('2026-11-30',$planRequest['context']['as_of']);
            $this->assertSame('Asia/Aden',$planRequest['context']['timezone']);
            $this->assertSame('2026-11-30T09:30:00.000000Z',$analyticsRequest['as_of']);
            $this->assertSame(['start_utc'=>'2026-11-23T21:00:00.000000Z','end_utc'=>'2026-11-30T21:00:00.000000Z'],$analyticsRequest['periods'][0]['window']);
            $this->assertCount(1,$analyticsRequest['reading_sets']);
            $this->assertCount(1,$analyticsRequest['operations']);
            $this->assertSame('aggregate',$analyticsRequest['operations'][0]['operation']);
            $this->assertSame('blood_pressure',$analyticsRequest['operations'][0]['metric']);
            $this->assertSame([120,130],array_column($analyticsRequest['reading_sets'][0]['blood_pressure_readings'],'systolic'));
            $this->assertSame([80,85],array_column($analyticsRequest['reading_sets'][0]['blood_pressure_readings'],'diastolic'));
            $this->assertSame([72,null],array_column($analyticsRequest['reading_sets'][0]['blood_pressure_readings'],'pulse'));
            $this->assertArrayNotHasKey('id',$analyticsRequest['reading_sets'][0]['blood_pressure_readings'][0]);
            $this->assertStringNotContainsString('patient_id',json_encode($analyticsRequest,JSON_THROW_ON_ERROR));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_current_month_glucose_missing_days_uses_month_to_as_of_window_and_one_operation(): void
    {
        CarbonImmutable::setTestNow(new CarbonImmutable('2026-11-15T09:30:00Z')); // 12:30 Asia/Aden
        try {
            [$actor,$patient]=$this->patient(true);
            $this->reading($patient->id,$actor->id,'5.100','2026-10-31 21:00:00'); // Nov 1 local start included
            $this->reading($patient->id,$actor->id,'5.300','2026-11-15 09:29:59'); // immediately before as_of
            $this->reading($patient->id,$actor->id,'8.900','2026-11-15 09:30:00'); // effective end excluded
            $this->reading($patient->id,$actor->id,'9.900','2026-10-31 20:59:59'); // before month start
            $otherActor=User::factory()->create();
            $otherProfile=PersonalProfile::query()->create(['user_id'=>$otherActor->id,'full_name'=>'Other synthetic','date_of_birth'=>'1980-01-01','gender'=>'female','profile_completion_status'=>'complete']);
            $otherPatient=PatientProfile::query()->create(['personal_profile_id'=>$otherProfile->id,'patient_number'=>'O'.str_pad((string)$otherActor->id,7,'0',STR_PAD_LEFT),'created_by_user_id'=>$otherActor->id]);
            $this->reading($otherPatient->id,$otherActor->id,'19.900','2026-11-14 08:00:00');

            $periods=[['period_id'=>'glucose_current_month','start_date'=>'2026-11-01','end_date'=>'2026-11-15']];
            $operations=[['operation_id'=>'glucose_missing_days_current_month','operation'=>'missing_days','metric'=>'blood_glucose','period_id'=>'glucose_current_month']];
            $this->fakeTurn($operations,$periods);
            $this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
                'message'=>'ما الأيام التي لم أسجل فيها قراءات السكر خلال هذا الشهر؟',
            ])->assertOk()->assertJsonPath('status','completed')
                ->assertJsonPath('result_metadata.operations.0.operation_id','glucose_missing_days_current_month')
                ->assertJsonPath('facts.0.value.operation','missing_days')
                ->assertJsonPath('facts.0.value.periods.0.period_id','glucose_current_month');

            $planRequest=$this->sent[0]['data']; $analyticsRequest=$this->sent[1]['data'];
            $this->assertSame('2026-11-15',$planRequest['context']['as_of']);
            $this->assertSame('Asia/Aden',$planRequest['context']['timezone']);
            $this->assertSame('2026-11-15T09:30:00.000000Z',$analyticsRequest['as_of']);
            $this->assertSame(['start_utc'=>'2026-10-31T21:00:00.000000Z','end_utc'=>'2026-11-15T21:00:00.000000Z'],$analyticsRequest['periods'][0]['window']);
            $this->assertCount(1,$analyticsRequest['reading_sets']);
            $this->assertCount(1,$analyticsRequest['operations']);
            $this->assertSame('glucose_missing_days_current_month',$analyticsRequest['operations'][0]['operation_id']);
            $this->assertSame('missing_days',$analyticsRequest['operations'][0]['operation']);
            $this->assertSame('blood_glucose',$analyticsRequest['operations'][0]['metric']);
            $this->assertSame('glucose_current_month',$analyticsRequest['operations'][0]['period_id']);
            $this->assertSame(['5.100','5.300'],array_column($analyticsRequest['reading_sets'][0]['blood_glucose_readings'],'value'));
            $this->assertArrayNotHasKey('id',$analyticsRequest['reading_sets'][0]['blood_glucose_readings'][0]);
            $this->assertStringNotContainsString('patient_id',json_encode($analyticsRequest,JSON_THROW_ON_ERROR));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_empty_current_month_glucose_missing_days_preserves_no_data_and_incomplete_today(): void
    {
        CarbonImmutable::setTestNow(new CarbonImmutable('2026-11-15T09:30:00Z'));
        try {
            [$actor,$patient]=$this->patient(true);
            $periods=[['period_id'=>'glucose_current_month','start_date'=>'2026-11-01','end_date'=>'2026-11-15']];
            $operations=[['operation_id'=>'glucose_missing_days_current_month','operation'=>'missing_days',
                'metric'=>'blood_glucose','period_id'=>'glucose_current_month']];
            $this->fakeTurn($operations,$periods,['no_data']);

            $response=$this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
                'message'=>'ما الأيام التي لم أسجل فيها السكر هذا الشهر؟','timezone'=>'Asia/Aden',
            ]);
            $response->assertOk()->assertJsonPath('status','completed')
                ->assertJsonPath('result_metadata.operations.0.status','no_data')
                ->assertJsonPath('facts.0.value.status','no_data')
                ->assertJsonPath('facts.0.value.data.fully_missing_days',[])
                ->assertJsonPath('facts.0.value.data.partial_coverage_days',['2026-11-15']);

            $analyticsRequest=$this->sent[1]['data'];
            $this->assertSame([],$analyticsRequest['reading_sets'][0]['blood_glucose_readings']);
            $this->assertSame('2026-11-15T09:30:00.000000Z',$analyticsRequest['as_of']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_compound_operation_failure_keeps_independent_successful_results(): void
    {
        [$actor,$patient]=$this->patient(true);
        $this->reading($patient->id,$actor->id,'5.200','2025-01-02 08:00:00');
        $periods=[['period_id'=>'p1','start_date'=>'2025-01-01','end_date'=>'2025-01-07']];
        $operations=[
            ['operation_id'=>'avg','operation'=>'aggregate','metric'=>'blood_glucose','period_id'=>'p1'],
            ['operation_id'=>'max','operation'=>'extrema','metric'=>'blood_glucose','period_id'=>'p1'],
            ['operation_id'=>'missing','operation'=>'missing_days','metric'=>'blood_glucose','period_id'=>'p1'],
        ];
        $this->fakeTurn($operations,$periods,['completed','failed','completed']);
        $response=$this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',['message'=>'حلل قراءات السكر']);
        $response->assertOk()->assertJsonPath('status','completed')->assertJsonPath('result_metadata.analytics_status','partial')
            ->assertJsonPath('result_metadata.operations.0.status','completed')
            ->assertJsonPath('result_metadata.operations.1.status','failed')
            ->assertJsonPath('result_metadata.operations.2.status','completed')
            ->assertJsonPath('facts.0.value.status','completed')->assertJsonPath('facts.1.value.status','failed')
            ->assertJsonPath('facts.2.value.status','completed');
        $this->assertCount(1,$this->sent[1]['data']['reading_sets']);
        $this->assertCount(3,$this->sent[1]['data']['operations']);
    }

    public function test_weekly_glucose_comparison_aligns_current_and_baseline_utc_windows_to_one_turn_as_of(): void
    {
        CarbonImmutable::setTestNow(new CarbonImmutable('2026-11-25T09:30:00Z'));
        try {
            [$actor,$patient]=$this->patient(true);
            $this->reading($patient->id,$actor->id,'4.900','2026-11-13 21:00:00'); // baseline start inclusive
            $this->reading($patient->id,$actor->id,'5.100','2026-11-18 09:29:59'); // baseline end minus one second
            $this->reading($patient->id,$actor->id,'8.100','2026-11-18 09:30:00'); // baseline end excluded
            $this->reading($patient->id,$actor->id,'5.300','2026-11-20 21:00:00'); // current start inclusive
            $this->reading($patient->id,$actor->id,'5.500','2026-11-25 09:29:59'); // current end minus one second
            $this->reading($patient->id,$actor->id,'8.900','2026-11-25 09:30:00'); // current end excluded

            $periods=[
                ['period_id'=>'glucose_previous_week','start_date'=>'2026-11-14','end_date'=>'2026-11-18'],
                ['period_id'=>'glucose_current_week','start_date'=>'2026-11-21','end_date'=>'2026-11-25'],
            ];
            $operations=[['operation_id'=>'glucose_weekly_comparison','operation'=>'comparison','metric'=>'blood_glucose',
                'baseline_period_id'=>'glucose_previous_week','comparison_period_id'=>'glucose_current_week']];
            $this->fakeTurn($operations,$periods);

            $this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
                'message'=>'هل متوسط السكر هذا الأسبوع أعلى من الأسبوع الماضي؟','timezone'=>'Asia/Aden',
            ])->assertOk()->assertJsonPath('result_metadata.operations.0.operation_id','glucose_weekly_comparison');

            $planRequest=$this->sent[0]['data']; $analyticsRequest=$this->sent[1]['data'];
            $this->assertSame('2026-11-25',$planRequest['context']['as_of']);
            $this->assertSame('Asia/Aden',$planRequest['context']['timezone']);
            $this->assertSame('2026-11-25T09:30:00.000000Z',$analyticsRequest['as_of']);
            $windows=[];
            foreach($analyticsRequest['periods'] as $period) $windows[$period['period_id']]=$period['window'];
            $this->assertSame(['start_utc'=>'2026-11-13T21:00:00.000000Z','end_utc'=>'2026-11-18T09:30:00.000000Z'],$windows['glucose_previous_week']);
            $this->assertSame(['start_utc'=>'2026-11-20T21:00:00.000000Z','end_utc'=>'2026-11-25T09:30:00.000000Z'],$windows['glucose_current_week']);
            $baselineSeconds=(new \DateTimeImmutable($windows['glucose_previous_week']['end_utc']))->getTimestamp()
                -(new \DateTimeImmutable($windows['glucose_previous_week']['start_utc']))->getTimestamp();
            $currentSeconds=(new \DateTimeImmutable($windows['glucose_current_week']['end_utc']))->getTimestamp()
                -(new \DateTimeImmutable($windows['glucose_current_week']['start_utc']))->getTimestamp();
            $this->assertSame($baselineSeconds,$currentSeconds);
            $this->assertSame(['4.900','5.100'],array_column($analyticsRequest['reading_sets'][0]['blood_glucose_readings'],'value'));
            $this->assertSame(['5.300','5.500'],array_column($analyticsRequest['reading_sets'][1]['blood_glucose_readings'],'value'));
            $this->assertSame('comparison',$analyticsRequest['operations'][0]['operation']);
            $this->assertSame('blood_glucose',$analyticsRequest['operations'][0]['metric']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_saturday_weekly_comparison_uses_nonzero_as_of_aligned_half_open_windows(): void
    {
        CarbonImmutable::setTestNow(new CarbonImmutable('2026-11-21T03:00:00Z')); // Saturday 06:00 Asia/Aden
        try {
            [$actor,$patient]=$this->patient(true);
            $this->reading($patient->id,$actor->id,'4.900','2026-11-13 21:00:00'); // baseline start included
            $this->reading($patient->id,$actor->id,'8.100','2026-11-14 03:00:00'); // baseline end excluded
            $this->reading($patient->id,$actor->id,'5.300','2026-11-20 21:00:00'); // current start included
            $this->reading($patient->id,$actor->id,'8.900','2026-11-21 03:00:00'); // effective current end excluded
            $periods=[
                ['period_id'=>'glucose_previous_week','start_date'=>'2026-11-14','end_date'=>'2026-11-14'],
                ['period_id'=>'glucose_current_week','start_date'=>'2026-11-21','end_date'=>'2026-11-21'],
            ];
            $operations=[['operation_id'=>'glucose_weekly_comparison','operation'=>'comparison','metric'=>'blood_glucose',
                'baseline_period_id'=>'glucose_previous_week','comparison_period_id'=>'glucose_current_week']];
            $this->fakeTurn($operations,$periods);

            $this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
                'message'=>'هل متوسط السكر هذا الأسبوع أعلى من الأسبوع الماضي؟','timezone'=>'Asia/Aden',
            ])->assertOk()->assertJsonPath('result_metadata.operations.0.operation_id','glucose_weekly_comparison');

            $planRequest=$this->sent[0]['data']; $analyticsRequest=$this->sent[1]['data'];
            $this->assertSame('2026-11-21',$planRequest['context']['as_of']);
            $this->assertSame('2026-11-21T03:00:00.000000Z',$analyticsRequest['as_of']);
            $windows=[];
            foreach($analyticsRequest['periods'] as $period) $windows[$period['period_id']]=$period['window'];
            $baselineStart=new \DateTimeImmutable($windows['glucose_previous_week']['start_utc']);
            $baselineEnd=new \DateTimeImmutable($windows['glucose_previous_week']['end_utc']);
            $currentStart=new \DateTimeImmutable($windows['glucose_current_week']['start_utc']);
            $currentEnd=new \DateTimeImmutable($windows['glucose_current_week']['end_utc']);
            $this->assertSame('2026-11-14 00:00:00',$baselineStart->setTimezone(new \DateTimeZone('Asia/Aden'))->format('Y-m-d H:i:s'));
            $this->assertSame('2026-11-21 00:00:00',$currentStart->setTimezone(new \DateTimeZone('Asia/Aden'))->format('Y-m-d H:i:s'));
            $this->assertSame('2026-11-21T03:00:00.000000Z',$currentEnd->format('Y-m-d\TH:i:s.u\Z'));
            $this->assertSame(7*86400,$currentEnd->getTimestamp()-$baselineEnd->getTimestamp());
            $this->assertSame($currentEnd->getTimestamp()-$currentStart->getTimestamp(),$baselineEnd->getTimestamp()-$baselineStart->getTimestamp());
            $this->assertGreaterThan(0,$currentEnd->getTimestamp()-$currentStart->getTimestamp());
            $this->assertSame('2026-11-14T03:00:00.000000Z',$baselineEnd->format('Y-m-d\TH:i:s.u\Z'));
            $this->assertSame(['4.900'],array_column($analyticsRequest['reading_sets'][0]['blood_glucose_readings'],'value'));
            $this->assertSame(['5.300'],array_column($analyticsRequest['reading_sets'][1]['blood_glucose_readings'],'value'));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_non_aden_weekly_comparison_stops_before_patient_reading_retrieval(): void
    {
        [$actor,$patient]=$this->patient(true);
        $this->reading($patient->id,$actor->id,'5.200','2026-11-25 08:00:00');
        $queries=[]; DB::listen(static function(QueryExecuted $query) use (&$queries):void {
            if(str_contains($query->sql,'blood_glucose_readings')) $queries[]=$query->sql;
        });
        $this->sent=[];
        Http::fake(function(Request $request) {
            $this->sent[]=['url'=>$request->url(),'data'=>$request->data()];
            if($this->path($request->url())==='/api/v2/assistant/plan') return Http::response([
                'status'=>'unsupported','plan_type'=>null,'query_type'=>null,'metric'=>null,'start_date'=>null,'end_date'=>null,
                'periods'=>[],'operations'=>[],
            ],200);
            return Http::response([],500);
        });
        $this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
            'message'=>'هل متوسط السكر هذا الأسبوع أعلى من الأسبوع الماضي؟','timezone'=>'Asia/Riyadh',
        ])->assertOk()->assertJsonPath('status','error')->assertJsonPath('error_category','unsupported_input');
        $this->assertCount(1,$this->sent);
        $this->assertSame('/api/v2/assistant/plan',$this->path($this->sent[0]['url']));
        $this->assertSame([],$queries);
    }

    public function test_analytics_v2_upstream_failure_keeps_safe_response_and_logs_only_failure_metadata(): void
    {
        [$actor,$patient]=$this->patient(true);
        $this->reading($patient->id,$actor->id,'5.200','2025-01-02 08:00:00');
        $this->sent=[];
        Log::spy();
        Http::fake(function(Request $request) {
            $path=$this->path($request->url());
            $this->sent[]=['url'=>$request->url(),'data'=>$request->data()];
            if ($path==='/api/v2/assistant/plan') return Http::response([
                'status'=>'planned','plan_type'=>'analytics_operations','clarification_target'=>null,
                'query_type'=>null,'metric'=>null,'start_date'=>null,'end_date'=>null,
                'periods'=>[['period_id'=>'p1','start_date'=>'2025-01-01','end_date'=>'2025-01-07']],
                'operations'=>[['operation_id'=>'op1','operation'=>'aggregate','metric'=>'blood_glucose','period_id'=>'p1']],
            ],200);
            if ($path==='/api/v2/analytics') return Http::response([],500);
            return Http::response([],500);
        });

        $response=$this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
            'message'=>'ما متوسط السكر خلال الفترة من 1 إلى 7 يناير 2025؟',
        ]);
        $response->assertOk()->assertJsonPath('status','error')->assertJsonPath('error_category','unavailable');
        Log::shouldHaveReceived('warning')->with('intelligence.analytics_v2.upstream_failure', Mockery::on(
            static fn(array $context):bool => ($context['category']??null)==='http_status'
                && ($context['http_status']??null)===500
                && count(array_intersect(array_keys($context),['category','http_status','correlation_id']))===count($context),
        ));
        Log::shouldHaveReceived('warning')->with('intelligence.assistant.pipeline_failure', Mockery::on(
            static fn(array $context):bool => ($context['stage']??null)==='analytics_operations_or_response'
                && ($context['category']??null)==='runtime'
                && ($context['exception_class']??null)===\RuntimeException::class
                && isset($context['correlation_id'])
                && count(array_intersect(array_keys($context),['stage','category','exception_class','correlation_id']))===count($context),
        ));
    }

    public function test_no_data_and_insufficient_data_are_successful_operation_outcomes(): void
    {
        [$actor,$patient]=$this->patient(true);
        $periods=[['period_id'=>'p1','start_date'=>'2025-01-01','end_date'=>'2025-01-07']];
        $operations=[['operation_id'=>'op1','operation'=>'aggregate','metric'=>'blood_glucose','period_id'=>'p1']];
        foreach (['no_data','insufficient_data'] as $status) {
            if($status==='insufficient_data') $this->reading($patient->id,$actor->id,'5.200','2025-01-02 08:00:00');
            $this->fakeTurn($operations,$periods,[$status]);
            $response=$this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',['message'=>'حلل قراءات السكر']);
            $response->assertOk()->assertJsonPath('status','completed')->assertJsonPath('result_metadata.analytics_status','completed')
                ->assertJsonPath('result_metadata.operations.0.status',$status);
        }
    }

    public function test_failed_operation_does_not_discard_independent_success(): void
    {
        [$actor,$patient]=$this->patient(true);
        $this->reading($patient->id,$actor->id,'6.100','2025-01-02 08:00:00');
        $periods=[['period_id'=>'p1','start_date'=>'2025-01-01','end_date'=>'2025-01-07']];
        $operations=[
            ['operation_id'=>'op_failed','operation'=>'aggregate','metric'=>'blood_glucose','period_id'=>'p1'],
            ['operation_id'=>'op_ok','operation'=>'missing_days','metric'=>'blood_glucose','period_id'=>'p1'],
        ];
        $this->fakeTurn($operations,$periods,['failed','completed']);
        $response=$this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',['message'=>'حلل البيانات والفجوات']);
        $response->assertOk()->assertJsonPath('status','completed')->assertJsonPath('result_metadata.analytics_status','partial')
            ->assertJsonPath('result_metadata.operations.0.status','failed')->assertJsonPath('result_metadata.operations.1.status','completed')
            ->assertJsonPath('facts.1.value.operation_id','op_ok');
    }

    public function test_unknown_source_reference_fails_closed_before_assistant_generation(): void
    {
        [$actor,$patient]=$this->patient(true);
        $this->reading($patient->id,$actor->id,'5.200','2025-01-02 08:00:00');
        $operations=[['operation_id'=>'op_ext','operation'=>'extrema','metric'=>'blood_glucose','period_id'=>'p1']];
        $periods=[['period_id'=>'p1','start_date'=>'2025-01-01','end_date'=>'2025-01-07']];
        $this->fakeTurn($operations,$periods,[],true);
        $response=$this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',['message'=>'أعلى قراءة']);
        $response->assertOk()->assertJsonPath('status','error')->assertJsonPath('error_category','unavailable');
        $this->assertCount(2,$this->sent); $this->assertSame('/api/v2/analytics',$this->path($this->sent[1]['url']));
        $this->assertFalse(collect($this->sent)->contains(fn($call)=>$this->path($call['url'])==='/api/v1/assistant'));
    }

    public function test_unauthorized_patient_is_rejected_before_planning_or_retrieval(): void
    {
        [$actor,$patient]=$this->patient(false);
        $queries=[]; DB::listen(static function(QueryExecuted $query) use (&$queries):void {
            if(str_contains($query->sql,'blood_glucose_readings')||str_contains($query->sql,'blood_pressure_readings')) $queries[]=$query->sql;
        });
        $response=$this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
            'message'=>'كيف كان ضغط الدم لدي خلال آخر سبعة أيام؟',
        ]);
        $response->assertForbidden(); Http::assertNothingSent(); $this->assertSame([],$queries);
    }

    public function test_legacy_statistics_count_plan_uses_v1_and_preserves_named_month_window(): void
    {
        [$actor,$patient]=$this->patient(true);
        CarbonImmutable::setTestNow(new CarbonImmutable('2026-11-30T09:30:00Z'));
        $this->reading($patient->id,$actor->id,'5.600','2026-11-25 07:35:58');
        $this->sent=[];
        Http::fake(function(Request $request) {
            $this->sent[]=['url'=>$request->url(),'data'=>$request->data()];
            if($this->path($request->url())==='/api/v2/assistant/plan') return Http::response(array_merge(
                $this->legacyPlan('statistics','blood_glucose'), ['start_date'=>'2026-11-01','end_date'=>'2026-11-30'],
            ),200);
            if($this->path($request->url())==='/api/v1/analytics') return Http::response($this->legacyAnalyticsResponse($request->data()),200);
            if($this->path($request->url())==='/api/v1/assistant') {
                $facts=array_map(static fn(array $fact):array=>[...$fact,'unit'=>$fact['unit']??null],$request->data()['facts']);
                return Http::response(['request_id'=>$request->data()['request_id'],'status'=>'completed','language'=>'ar',
                    'facts'=>$facts,'explanation'=>'تم عرض عدد القراءات للفترة المحددة.','referenced_fact_ids'=>array_column($facts,'fact_id'),
                    'error_category'=>null],200);
            }
            return Http::response([],200);
        });
        try {
            $this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
                'message'=>'كم عدد قراءات سكر الدم التي سجلتها خلال شهر نوفمبر 2026؟',
            ])->assertOk()->assertJsonPath('status','completed');
        } finally {
            CarbonImmutable::setTestNow();
        }
        $this->assertSame('/api/v1/analytics',$this->path($this->sent[1]['url']));
        $this->assertSame('2026-11-01',$this->sent[1]['data']['analysis_period']['start_date']);
        $this->assertSame('2026-11-30',$this->sent[1]['data']['analysis_period']['end_date']);
        $this->assertCount(1,$this->sent[1]['data']['current_readings']['blood_glucose_readings']);
        $this->assertSame('5.600',$this->sent[1]['data']['current_readings']['blood_glucose_readings'][0]['value']);
        $this->assertFalse(collect($this->sent)->contains(fn($call)=>$this->path($call['url'])==='/api/v2/analytics'));
        $this->assertSame('2026-11-01',$this->sent[2]['data']['context']['start_date']);
        $this->assertSame('2026-11-30',$this->sent[2]['data']['context']['end_date']);
    }

    public function test_qualitative_glucose_status_plan_uses_v1_statistics_and_forwards_period_dates(): void
    {
        [$actor,$patient]=$this->patient(true);
        CarbonImmutable::setTestNow(new CarbonImmutable('2026-11-30T09:30:00Z'));
        $this->reading($patient->id,$actor->id,'5.600','2026-11-25 07:35:58');
        $this->sent=[];
        Http::fake(function(Request $request) {
            $this->sent[]=['url'=>$request->url(),'data'=>$request->data()];
            $path=$this->path($request->url());
            if($path==='/api/v2/assistant/plan') return Http::response(array_merge(
                $this->legacyPlan('statistics','blood_glucose'), ['start_date'=>'2026-11-24','end_date'=>'2026-11-30'],
            ),200);
            if($path==='/api/v1/analytics') return Http::response($this->legacyAnalyticsResponse($request->data()),200);
            if($path==='/api/v1/assistant') {
                $facts=array_map(static fn(array $fact):array=>[...$fact,'unit'=>$fact['unit']??null],$request->data()['facts']);
                return Http::response(['request_id'=>$request->data()['request_id'],'status'=>'completed','language'=>'ar',
                    'facts'=>$facts,'explanation'=>'ملخص تجريبي.','referenced_fact_ids'=>array_column($facts,'fact_id'),
                    'error_category'=>null],200);
            }
            return Http::response([],500);
        });

        try {
            $this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
                'message'=>'هل كان السكر مرتفعًا الأسبوع الماضي؟',
            ])->assertOk()->assertJsonPath('status','completed');
        } finally {
            CarbonImmutable::setTestNow();
        }

        $this->assertSame('/api/v1/analytics',$this->path($this->sent[1]['url']));
        $this->assertSame('/api/v1/assistant',$this->path($this->sent[2]['url']));
        $this->assertSame('blood_glucose',$this->sent[2]['data']['scope']);
        $this->assertSame('هل كان السكر مرتفعًا الأسبوع الماضي؟',$this->sent[2]['data']['question']);
        $this->assertSame('2026-11-24',$this->sent[2]['data']['context']['start_date']);
        $this->assertSame('2026-11-30',$this->sent[2]['data']['context']['end_date']);
        $this->assertFalse(collect($this->sent)->contains(fn($call)=>$this->path($call['url'])==='/api/v2/analytics'));
    }

    public function test_aggregate_reading_budget_rejects_before_sending_v2_request(): void
    {
        [$actor,$patient]=$this->patient(true);
        $periods=[]; $operations=[];
        for($periodIndex=0;$periodIndex<4;$periodIndex++) {
            $start=(new \DateTimeImmutable('2025-01-01'))->modify('+'.($periodIndex*7).' days')->format('Y-m-d');
            $end=(new \DateTimeImmutable($start))->modify('+6 days')->format('Y-m-d');
            $periodId='p'.($periodIndex+1); $periods[]=['period_id'=>$periodId,'start_date'=>$start,'end_date'=>$end];
            foreach(['blood_glucose','blood_pressure'] as $metric) {
                $operations[]=['operation_id'=>'op_'.count($operations),'operation'=>'aggregate','metric'=>$metric,'period_id'=>$periodId];
                $chunk=[];
                for($i=0;$i<5001;$i++) {
                    $common=['patient_id'=>$patient->id,'recorded_by'=>$actor->id,'measured_at'=>$start.' 08:00:00','measured_at_timezone'=>'UTC',
                        'timestamp_status'=>'resolved','created_at'=>now(),'updated_at'=>now()];
                    $chunk[]=$metric==='blood_glucose'?$common+['value'=>'5.200','unit'=>'mmol/L','context'=>'unspecified']
                        :$common+['systolic'=>120,'diastolic'=>80,'pulse'=>70,'unit'=>'mmHg','notes'=>null];
                    if(count($chunk)===250) {
                        DB::table($metric==='blood_glucose'?'blood_glucose_readings':'blood_pressure_readings')->insert($chunk);
                        $chunk=[];
                    }
                }
                if($chunk!==[]) DB::table($metric==='blood_glucose'?'blood_glucose_readings':'blood_pressure_readings')->insert($chunk);
            }
        }
        $this->sent=[]; $this->plan=['periods'=>$periods,'operations'=>$operations];
        Http::fake(function(Request $request) {
            $this->sent[]=['url'=>$request->url(),'data'=>$request->data()];
            if($this->path($request->url())==='/api/v2/assistant/plan') return Http::response(['status'=>'planned','plan_type'=>'analytics_operations','query_type'=>null,'metric'=>null,'start_date'=>null,'end_date'=>null,...$this->plan],200);
            return Http::response([],500);
        });
        $response=$this->actingAs($actor)->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',['message'=>'حلل قراءات الأسابيع الأربعة']);
        $response->assertOk()->assertJsonPath('status','error')->assertJsonPath('error_category','unavailable');
        $this->assertCount(1,$this->sent); $this->assertSame('/api/v2/assistant/plan',$this->path($this->sent[0]['url']));
    }

    private function fakeTurn(array $operations,array $periods,array $outcomes=[],bool $unknownSource=false):void
    {
        $this->sent=[]; $this->plan=['periods'=>$periods,'operations'=>$operations]; $this->outcomes=$outcomes;
        Http::fake(function(Request $request) use($unknownSource) {
            $url=$this->path($request->url()); $data=$request->data(); $this->sent[]=['url'=>$request->url(),'data'=>$data];
            if($url==='/api/v2/assistant/plan') return Http::response(['status'=>'planned','plan_type'=>'analytics_operations','clarification_target'=>null,
                'query_type'=>null,'metric'=>null,'start_date'=>null,'end_date'=>null,...$this->plan],200);
            if($url==='/api/v2/analytics') {
                $results=[]; foreach($data['operations'] as $index=>$operation) $results[]=$this->v2Result($operation,$data,$this->outcomes[$index]??'completed',$unknownSource);
                $failures=count(array_filter($results,fn($row)=>in_array($row['status'],['failed','unsupported'],true)));
                return Http::response(['contract_version'=>'2','algorithm_version'=>'2.0.0','request_id'=>$data['request_id'],
                    'status'=>$failures===0?'completed':($failures===count($results)?'failed':'partial'),'results'=>$results],200);
            }
            if($url==='/api/v1/assistant') return Http::response(['request_id'=>$data['request_id'],'status'=>'completed','language'=>'ar','facts'=>$data['facts'],
                'explanation'=>'تم تحليل النتائج المتاحة.','referenced_fact_ids'=>array_column($data['facts'],'fact_id'),'error_category'=>null],200);
            return Http::response([],500);
        });
    }

    private function legacyAnalyticsResponse(array $request):array
    {
        $analysis=$request['analysis_period'];
        $glucoseCount=count($request['current_readings']['blood_glucose_readings']);
        $emptyStatistic=static fn(int $count=0):array=>['reading_count'=>$count,'mean'=>null,'minimum'=>null,'maximum'=>null];
        $trend=['status'=>'not_requested','delta'=>null,'percent_delta'=>null,'direction'=>null];
        $zero=['blood_pressure'=>0,'blood_glucose'=>0];
        $emptyCoverage=['fully_missing_days'=>[],'partial_coverage_days'=>[]];
        $excluded=['blood_pressure'=>['after_as_of'=>0,'outside_window'=>0],
            'blood_glucose'=>['after_as_of'=>0,'outside_window'=>0]];
        $coverage=['blood_pressure'=>$emptyCoverage,'blood_glucose'=>$emptyCoverage];
        return [
            'contract_version'=>'1','algorithm_version'=>'1.0.0','request_id'=>$request['request_id'],'status'=>'insufficient_data',
            'analysis'=>['period'=>$analysis['period'],'timezone'=>$analysis['timezone'],'as_of'=>$request['as_of'],
                'current_window'=>$analysis['current_window'],'comparison_window'=>null],
            'summary'=>['blood_pressure'=>'insufficient_data','blood_glucose'=>'insufficient_data'],
            'metrics'=>[
                'blood_pressure'=>['reading_count'=>0,'unit'=>'mmHg','systolic'=>$emptyStatistic(),'diastolic'=>$emptyStatistic(),'pulse'=>$emptyStatistic()],
                'blood_glucose'=>['reading_count'=>$glucoseCount,'unit'=>'mmol/L','mean'=>null,'minimum'=>null,'maximum'=>null,
                    'by_context'=>['fasting'=>$emptyStatistic(),'after_meal'=>$emptyStatistic(),'random'=>$emptyStatistic(),
                        'unspecified'=>$emptyStatistic($glucoseCount)]],
            ],
            'time_series'=>['blood_pressure'=>[],'blood_glucose'=>[]],
            'trends'=>['systolic'=>$trend,'diastolic'=>$trend,'pulse'=>$trend,'blood_glucose'=>$trend],
            'data_quality'=>[
                'received'=>['current'=>['blood_pressure'=>0,'blood_glucose'=>$glucoseCount],'comparison'=>$zero],
                'included'=>['current'=>['blood_pressure'=>0,'blood_glucose'=>$glucoseCount],'comparison'=>$zero],
                'excluded'=>['current'=>$excluded,'comparison'=>$excluded],
                'duplicate_timestamp_groups'=>['current'=>$zero,'comparison'=>$zero],
                'duplicate_excess_readings'=>['current'=>$zero,'comparison'=>$zero],
                'null_pulse_count'=>['current'=>0,'comparison'=>0],'incomplete_current_day'=>null,
                'day_coverage'=>['current'=>$coverage,'comparison'=>$coverage],'warnings'=>[],
            ],
            'limitations'=>['Synthetic feature-test response.'],
        ];
    }

    private function v2Result(array $operation,array $request,string $status,bool $unknownSource):array
    {
        $ids=$operation['operation']==='comparison'?[$operation['baseline_period_id'],$operation['comparison_period_id']]:[$operation['period_id']];
        $periodRows=[]; foreach($ids as $id) { $period=collect($request['periods'])->firstWhere('period_id',$id); $start=$period['window']['start_utc']; $end=$period['window']['end_utc']; $effective=min(new \DateTimeImmutable($end),new \DateTimeImmutable($request['as_of']));
            $periodRows[]=['period_id'=>$id,'start_utc'=>$start,'end_utc'=>$end,'effective_end_utc'=>$effective->format('Y-m-d\TH:i:s.u\Z')]; }
        if($operation['operation']==='comparison' && $status==='completed') $status='no_data';
        if(in_array($status,['failed','unsupported'],true)) return ['operation_id'=>$operation['operation_id'],'operation'=>$operation['operation'],'metric'=>$operation['metric'],'periods'=>$periodRows,'status'=>$status,'data'=>null,'error'=>['code'=>$status==='failed'?'calculation_failed':'unsupported_operation','message'=>'safe operation error']];
        $set=$request['reading_sets'][0]; $count=count($set[$operation['metric']==='blood_glucose'?'blood_glucose_readings':'blood_pressure_readings']);
        $periodId=$ids[0]; $metric=$operation['metric'];
        $data=match($operation['operation']) {
            'aggregate'=>['kind'=>'aggregate','metric'=>$metric,'period_id'=>$periodId,'reading_count'=>$status==='no_data'?0:$count,'unit'=>$metric==='blood_glucose'?'mmol/L':'mmHg',
                'glucose'=>$metric==='blood_glucose'?['reading_count'=>$status==='no_data'?0:$count,'mean'=>$status!=='no_data'&&$count?'5.20':null,'minimum'=>$status!=='no_data'&&$count?'5.20':null,'maximum'=>$status!=='no_data'&&$count?'5.20':null]:null,
                'blood_pressure'=>$metric==='blood_pressure'?['reading_count'=>$count,'unit'=>'mmHg','systolic'=>['reading_count'=>$count,'mean'=>$count?'120.00':null,'minimum'=>$count?120:null,'maximum'=>$count?120:null],'diastolic'=>['reading_count'=>$count,'mean'=>$count?'80.00':null,'minimum'=>$count?80:null,'maximum'=>$count?80:null],'pulse'=>['reading_count'=>$count,'mean'=>$count?'70.00':null,'minimum'=>$count?70:null,'maximum'=>$count?70:null]]:null],
            'extrema'=>['kind'=>'extrema','metric'=>$metric,'period_id'=>$periodId,'source_reading_count'=>$count,
                'glucose_minimum'=>$metric==='blood_glucose'&&$count?['value'=>'5.20','measured_at'=>$set['blood_glucose_readings'][0]['measured_at'],'source_ref'=>$unknownSource?'unknown_source_ref_000001':$set['blood_glucose_readings'][0]['source_ref']]:null,
                'glucose_maximum'=>$metric==='blood_glucose'&&$count?['value'=>'5.20','measured_at'=>$set['blood_glucose_readings'][0]['measured_at'],'source_ref'=>$unknownSource?'unknown_source_ref_000001':$set['blood_glucose_readings'][0]['source_ref']]:null,'blood_pressure'=>null],
            'daily_series'=>['kind'=>'daily_series','metric'=>$metric,'period_id'=>$periodId,'glucose_days'=>[],'blood_pressure_days'=>null],
            'missing_days'=>['kind'=>'missing_days','metric'=>$metric,'period_id'=>$periodId,'fully_missing_days'=>[],'partial_coverage_days'=>[]],
            'comparison'=>$this->comparisonData($metric,$ids),
        };
        if ($operation['operation']==='missing_days' && $status==='no_data') {
            $period=collect($request['periods'])->firstWhere('period_id',$periodId);
            $localAsOf=CarbonImmutable::parse($request['as_of'])->timezone('Asia/Aden')->toDateString();
            $localPeriodEnd=CarbonImmutable::parse($period['window']['end_utc'])
                ->timezone($request['timezone'])->subDay()->toDateString();
            if ($localPeriodEnd===$localAsOf) $data['partial_coverage_days']=[$localAsOf];
        }
        if ($operation['operation']==='comparison' && $status==='no_data') {
            $data['blood_glucose_change']=$data['systolic_change']=$data['diastolic_change']=$data['pulse_change']=null;
        }
        return ['operation_id'=>$operation['operation_id'],'operation'=>$operation['operation'],'metric'=>$metric,'periods'=>$periodRows,'status'=>$status,'data'=>$data,'error'=>null];
    }

    private function comparisonData(string $metric,array $ids):array
    {
        $periodAggregate=fn(string $id)=>['period_id'=>$id,'metric'=>$metric,'reading_count'=>0,'unit'=>$metric==='blood_glucose'?'mmol/L':'mmHg',
            'glucose'=>$metric==='blood_glucose'?['reading_count'=>0,'mean'=>null,'minimum'=>null,'maximum'=>null]:null,
            'blood_pressure'=>$metric==='blood_pressure'?['reading_count'=>0,'unit'=>'mmHg','systolic'=>['reading_count'=>0,'mean'=>null,'minimum'=>null,'maximum'=>null],'diastolic'=>['reading_count'=>0,'mean'=>null,'minimum'=>null,'maximum'=>null],'pulse'=>['reading_count'=>0,'mean'=>null,'minimum'=>null,'maximum'=>null]]:null];
        $change=['status'=>'insufficient_data','difference'=>null,'absolute_difference'=>null,'percentage_difference'=>null,'direction'=>null];
        return ['kind'=>'comparison','metric'=>$metric,'baseline'=>$periodAggregate($ids[0]),'comparison'=>$periodAggregate($ids[1]),
            'blood_glucose_change'=>$metric==='blood_glucose'?$change:null,'systolic_change'=>$metric==='blood_pressure'?$change:null,
            'diastolic_change'=>$metric==='blood_pressure'?$change:null,'pulse_change'=>$metric==='blood_pressure'?$change:null];
    }

    private function patient(bool $authorized):array
    {
        $actor=User::factory()->create(); $profile=PersonalProfile::query()->create(['user_id'=>$actor->id,'full_name'=>'Synthetic','date_of_birth'=>'1980-01-01','gender'=>'female','profile_completion_status'=>'complete']);
        $patient=PatientProfile::query()->create(['personal_profile_id'=>$profile->id,'patient_number'=>'T'.str_pad((string)$actor->id,7,'0',STR_PAD_LEFT),'created_by_user_id'=>$actor->id]);
        $actor->setRelation('personalProfile',$profile); $access=Mockery::mock(PatientDataAccessContract::class);
        $access->shouldReceive('allowsPatientSelfAccess')->with($actor,$patient->id)->andReturn($authorized);
        $access->shouldReceive('allowsCaregiverPermission')->with($actor,$patient->id,Mockery::type(PermissionGroup::class))->andReturnFalse();
        $this->app->instance(PatientDataAccessContract::class,$access);
        return [$actor,$patient];
    }

    private function reading(int $patientId,int $actorId,string $value,string $at):void
    {
        BloodGlucoseReading::query()->forceCreate(['patient_id'=>$patientId,'recorded_by'=>$actorId,'value'=>$value,'unit'=>'mmol/L','context'=>'unspecified',
            'measured_at'=>$at,'measured_at_timezone'=>'UTC','timestamp_status'=>'resolved']);
    }

    private function pressureReading(int $patientId,int $actorId,int $systolic,int $diastolic,?int $pulse,string $at):void
    {
        BloodPressureReading::query()->forceCreate(['patient_id'=>$patientId,'recorded_by'=>$actorId,'systolic'=>$systolic,'diastolic'=>$diastolic,
            'pulse'=>$pulse,'unit'=>'mmHg','measured_at'=>$at,'measured_at_timezone'=>'UTC','timestamp_status'=>'resolved']);
    }

    private function legacyPlan(string $type,string $metric):array
    {
        return ['status'=>'planned','plan_type'=>'legacy','query_type'=>$type,'metric'=>$metric,'start_date'=>null,'end_date'=>null,'periods'=>[],'operations'=>[]];
    }

    private function path(string $url):string { return parse_url($url,PHP_URL_PATH) ?: ''; }
}
