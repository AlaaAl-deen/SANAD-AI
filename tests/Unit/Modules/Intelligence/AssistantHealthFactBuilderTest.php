<?php

namespace Tests\Unit\Modules\Intelligence;

use App\Modules\HealthData\Models\BloodGlucoseReading;
use App\Modules\HealthData\Models\BloodPressureReading;
use App\Modules\Intelligence\Application\AssistantHealthFactBuilder;
use Tests\TestCase;

final class AssistantHealthFactBuilderTest extends TestCase
{
    private const REQUEST_ID='b645fbe5-093d-4aab-ae4b-d680035f12ac';

    public function test_latest_pressure_fact_contains_only_typed_verified_fields(): void
    {
        $row=new BloodPressureReading;
        $row->setRawAttributes(['id'=>99,'patient_id'=>42,'recorded_by'=>7,'systolic'=>127,'diastolic'=>83,'pulse'=>null,'unit'=>'mmHg','measured_at'=>'2025-01-02 10:15:30','notes'=>'private'],true);
        $fact=app(AssistantHealthFactBuilder::class)->latest('blood_pressure',$row,self::REQUEST_ID)[0];
        $this->assertSame('reading',$fact['fact_type']);
        $this->assertSame(['kind'=>'reading','measurement'=>'blood_pressure','systolic'=>127,'diastolic'=>83,'pulse'=>null,'unit'=>'mmHg','measured_at'=>'2025-01-02T10:15:30Z'],$fact['value']);
        $this->assertArrayNotHasKey('id',$fact['value']);
        $this->assertArrayNotHasKey('notes',$fact['value']);
    }

    public function test_glucose_period_fact_preserves_decimal_limits_records_and_truncation(): void
    {
        $rows=[];
        for($i=0;$i<10;$i++) {
            $row=new BloodGlucoseReading;
            $row->setRawAttributes(['id'=>$i+1,'patient_id'=>42,'recorded_by'=>7,'value'=>'5.275','unit'=>'mmol/L','measured_at'=>'2026-11-27 08:00:00','timestamp_status'=>'resolved','notes'=>'private'],true);
            $rows[]=$row;
        }
        $fact=app(AssistantHealthFactBuilder::class)->period('blood_glucose',['readings'=>$rows,'total_count'=>13],self::REQUEST_ID)[0];
        $this->assertSame('reading_set',$fact['fact_type']);
        $this->assertCount(10,$fact['value']['readings']);
        $this->assertSame(13,$fact['value']['total_count']);
        $this->assertTrue($fact['value']['truncated']);
        $this->assertSame('5.275',$fact['value']['readings'][0]['glucose_value']);
        $this->assertSame('mmol/L',$fact['value']['readings'][0]['unit']);
        $this->assertArrayNotHasKey('id',$fact['value']['readings'][0]);
    }

    public function test_empty_and_missing_latest_results_use_safe_findings(): void
    {
        $builder=app(AssistantHealthFactBuilder::class);
        $this->assertSame('no_readings',$builder->period('blood_glucose',['readings'=>[],'total_count'=>0],self::REQUEST_ID)[0]['value']['code']);
        $this->assertSame('latest_reading_unavailable',$builder->latest('blood_pressure',null,self::REQUEST_ID)[0]['value']['code']);
    }
}
