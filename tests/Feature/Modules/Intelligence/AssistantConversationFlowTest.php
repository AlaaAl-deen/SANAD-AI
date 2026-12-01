<?php

namespace Tests\Feature\Modules\Intelligence;

use App\Models\User;
use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\HealthData\Models\BloodPressureReading;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

final class AssistantConversationFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(AuditRecorder::class,Mockery::mock(AuditRecorder::class));
        config(['services.intelligence.base_url'=>'http://python.test:8001','services.intelligence.api_key'=>'synthetic-service-key']);
        Http::preventStrayRequests();
    }

    public function test_latest_reading_flow_uses_mocked_planner_and_explainer_without_sending_identity(): void
    {
        $actor=User::factory()->create();
        $personal=PersonalProfile::query()->create(['user_id'=>$actor->id,'full_name'=>'Synthetic','date_of_birth'=>'1980-01-01','gender'=>'female','profile_completion_status'=>'complete']);
        $patient=PatientProfile::query()->create(['personal_profile_id'=>$personal->id,'patient_number'=>'T'.str_pad((string)$actor->id,7,'0',STR_PAD_LEFT),'created_by_user_id'=>$actor->id]);
        $actor->setRelation('personalProfile',$personal);
        $this->actingAs($actor);
        $access=Mockery::mock(PatientDataAccessContract::class);
        $access->shouldReceive('allowsPatientSelfAccess')->with(Mockery::type(User::class),$patient->id)->andReturn(true);
        $this->app->instance(PatientDataAccessContract::class,$access);
        BloodPressureReading::query()->forceCreate([
            'patient_id'=>$patient->id,'systolic'=>127,'diastolic'=>83,'pulse'=>72,'unit'=>'mmHg',
            'measured_at'=>'2025-01-02 10:15:30','measured_at_timezone'=>'Asia/Aden','timestamp_status'=>'resolved',
            'recorded_by'=>$actor->id,'notes'=>'synthetic private note',
        ]);

        $sent=[];
        Http::fake(function (Request $request) use (&$sent) {
            $sent[]=['url'=>$request->url(),'data'=>$request->data()];
            if (str_ends_with($request->url(),'/api/v2/assistant/plan')) {
                return Http::response($this->legacyPlan('latest_reading','blood_pressure'),200);
            }
            $data=$request->data();
            return Http::response([
                'request_id'=>$data['request_id'],'status'=>'completed','language'=>'ar','facts'=>$data['facts'],
                'explanation'=>'آخر قراءة مسجلة هي 127/83 mmHg بتاريخ 2025-01-02T10:15:30Z.',
                'referenced_fact_ids'=>[$data['facts'][0]['fact_id']],'error_category'=>null,
            ],200);
        });

        $response=$this->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',['message'=>'ما آخر قراءة ضغط؟']);

        $response->assertOk()->assertJsonPath('status','completed')
            ->assertJsonPath('facts.0.fact_type','reading')
            ->assertJsonPath('facts.0.value.systolic',127)
            ->assertJsonPath('facts.0.value.diastolic',83)
            ->assertJsonPath('facts.0.value.measured_at','2025-01-02T10:15:30Z')
            ->assertJsonPath('explanation','آخر قراءة مسجلة هي 127/83 mmHg بتاريخ 2025-01-02T10:15:30Z.');
        $this->assertCount(2,$sent);
        $this->assertSame('http://python.test:8001/api/v2/assistant/plan',$sent[0]['url']);
        $this->assertSame('http://python.test:8001/api/v1/assistant',$sent[1]['url']);
        foreach ($sent as $call) {
            $json=json_encode($call['data'],JSON_THROW_ON_ERROR);
            $this->assertArrayNotHasKey('patient_id',$call['data']);
            $this->assertArrayNotHasKey('patient_profile_id',$call['data']);
            $this->assertStringNotContainsString('synthetic private note',$json);
        }
    }

    public function test_access_is_rechecked_after_planning_and_before_any_reading_query(): void
    {
        $actor=User::factory()->create();
        $personal=PersonalProfile::query()->create(['user_id'=>$actor->id,'full_name'=>'Synthetic','date_of_birth'=>'1980-01-01','gender'=>'female','profile_completion_status'=>'complete']);
        $patient=PatientProfile::query()->create(['personal_profile_id'=>$personal->id,'patient_number'=>'T'.str_pad((string)$actor->id,7,'0',STR_PAD_LEFT),'created_by_user_id'=>$actor->id]);
        $this->actingAs($actor);
        $access=Mockery::mock(PatientDataAccessContract::class);
        $access->shouldReceive('allowsPatientSelfAccess')->twice()->with($actor,$patient->id)->andReturn(true,false);
        $access->shouldReceive('allowsCaregiverPermission')->once()->with($actor,$patient->id,PermissionGroup::HealthDataView)->andReturnFalse();
        $this->app->instance(PatientDataAccessContract::class,$access);
        Http::fake(['*/assistant/plan'=>Http::response($this->legacyPlan('latest_reading','blood_pressure'),200)]);
        $healthQueries=[];
        \Illuminate\Support\Facades\DB::listen(static function (QueryExecuted $query) use (&$healthQueries): void {
            if (str_contains($query->sql,'blood_pressure_readings') || str_contains($query->sql,'blood_glucose_readings')) $healthQueries[]=$query->sql;
        });

        $this->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',['message'=>'ما آخر قراءة ضغط؟'])->assertForbidden();

        Http::assertSentCount(1);
        $this->assertSame([],$healthQueries,'A revoked authorization must stop retrieval.');
    }

    public function test_period_readings_use_inclusive_aden_dates_as_half_open_utc_boundaries(): void
    {
        $actor=User::factory()->create();
        $personal=PersonalProfile::query()->create(['user_id'=>$actor->id,'full_name'=>'Synthetic','date_of_birth'=>'1980-01-01','gender'=>'female','profile_completion_status'=>'complete']);
        $patient=PatientProfile::query()->create(['personal_profile_id'=>$personal->id,'patient_number'=>'T'.str_pad((string)$actor->id,7,'0',STR_PAD_LEFT),'created_by_user_id'=>$actor->id]);
        $this->actingAs($actor);
        $access=Mockery::mock(PatientDataAccessContract::class);
        $access->shouldReceive('allowsPatientSelfAccess')->with($actor,$patient->id)->andReturnTrue();
        $this->app->instance(PatientDataAccessContract::class,$access);
        foreach ([
            ['systolic'=>99,'measured_at'=>'2024-12-31 20:59:59'],
            ['systolic'=>120,'measured_at'=>'2024-12-31 21:00:00'],
            ['systolic'=>121,'measured_at'=>'2025-01-01 20:59:59'],
            ['systolic'=>130,'measured_at'=>'2025-01-01 21:00:00'],
        ] as $record) {
            BloodPressureReading::query()->forceCreate($record+[
                'patient_id'=>$patient->id,'diastolic'=>80,'pulse'=>70,'unit'=>'mmHg',
                'measured_at_timezone'=>'UTC','timestamp_status'=>'resolved','recorded_by'=>$actor->id,
            ]);
        }
        $seen=[];
        Http::fake(function (Request $request) use (&$seen) {
            $data=$request->data(); $seen[]=['url'=>$request->url(),'data'=>$data];
            if (str_ends_with($request->url(),'/assistant/plan')) return Http::response($this->legacyPlan('period_readings','blood_pressure','2025-01-01','2025-01-01'),200);
            return Http::response([
                'request_id'=>$data['request_id'],'status'=>'completed','language'=>'ar','facts'=>$data['facts'],
                'explanation'=>'قراءات اليوم المحدد.','referenced_fact_ids'=>[$data['facts'][0]['fact_id']],'error_category'=>null,
            ],200);
        });

        $response=$this->postJson('/api/v1/patient-profiles/'.$patient->id.'/assistant',[
            'message'=>'اعرض قراءات الضغط ليوم 2025-01-01','start_date'=>'2025-01-01','end_date'=>'2025-01-01',
        ]);

        $this->assertSame([120,121],array_column($response->json('facts.0.value.readings')??[],'systolic'),json_encode($response->json('facts.0.value.readings')));
        $response->assertOk()->assertJsonPath('facts.0.fact_type','reading_set')
            ->assertJsonPath('facts.0.value.total_count',2)
            ->assertJsonPath('facts.0.value.truncated',false)
            ->assertJsonPath('facts.0.value.readings.0.systolic',120)
            ->assertJsonPath('facts.0.value.readings.0.measured_at','2024-12-31T21:00:00Z')
            ->assertJsonPath('facts.0.value.readings.1.systolic',121)
            ->assertJsonPath('facts.0.value.readings.1.measured_at','2025-01-01T20:59:59Z');
        $this->assertSame('Asia/Aden',$seen[0]['data']['context']['timezone']);
        $this->assertSame(['2025-01-01','2025-01-01'],[$seen[0]['data']['context']['start_date'],$seen[0]['data']['context']['end_date']]);
    }

    private function legacyPlan(string $queryType, ?string $metric, ?string $start=null, ?string $end=null): array
    {
        return ['status'=>'planned','plan_type'=>'legacy','query_type'=>$queryType,'metric'=>$metric,
            'start_date'=>$start,'end_date'=>$end,'periods'=>[],'operations'=>[]];
    }
}
