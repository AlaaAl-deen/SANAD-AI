<?php

namespace Tests\Unit\Modules\Intelligence;

use App\Modules\Intelligence\Application\AssistantMedicationFactBuilder;
use App\Modules\MedicationAdherence\Models\DoseOccurrence;
use App\Modules\MedicationAdherence\Models\DoseReminder;
use App\Modules\MedicationManagement\Data\MedicationScheduleSnapshot;
use Illuminate\Support\Collection;
use Tests\TestCase;

final class AssistantMedicationFactBuilderTest extends TestCase
{
    private const REQUEST_ID='b645fbe5-093d-4aab-ae4b-d680035f12ac';

    public function test_schedule_projection_is_minimized_and_preserves_local_schedule_timezone_and_dates(): void
    {
        $snapshot=new MedicationScheduleSnapshot(51,42,'دواء تجريبي','private strength','5','mg','oral','daily',null,['08:15','20:30'],[],'Asia/Aden','2026-01-01',null,19,'ACTIVE','2026-01-02',null);
        $result=app(AssistantMedicationFactBuilder::class)->schedules([$snapshot],self::REQUEST_ID);
        $this->assertSame(['fact_id','fact_type','value'],array_keys($result['facts'][0]));
        $this->assertSame(['kind'=>'medication_schedule','medication_name'=>'دواء تجريبي','status'=>'ACTIVE','frequency_type'=>'daily','frequency_interval'=>null,'scheduled_times'=>['08:15','20:30'],'scheduled_days'=>[],'timezone'=>'Asia/Aden','medication_start_date'=>'2026-01-02','medication_end_date'=>null,'effective_start_date'=>'2026-01-01','effective_end_date'=>null],$result['facts'][0]['value']);
        $this->assertSame(1,$result['total_count']); $this->assertFalse($result['truncated']);
        $this->assertStringNotContainsString('51',json_encode($result['facts']));
        $this->assertStringNotContainsString('private strength',json_encode($result['facts']));
    }

    public function test_occurrence_projection_keeps_status_and_utc_precision_without_identifiers_or_event_data(): void
    {
        $row=new DoseOccurrence; $row->setRawAttributes(['id'=>9,'patient_profile_id'=>42,'medication_id'=>7,'medication_schedule_id'=>8,'medication_name_snapshot'=>'دواء','scheduled_at'=>'2026-02-03 04:05:06','timezone'=>'Asia/Riyadh','status'=>'TAKEN','actual_intake_at'=>null,'taken_recorded_at'=>'2026-02-03 04:06:07','skipped_at'=>null,'missed_at'=>null,'reason'=>'private reason'],true);
        $result=app(AssistantMedicationFactBuilder::class)->occurrences(['records'=>new Collection([$row]),'total_count'=>1],self::REQUEST_ID);
        $this->assertSame('2026-02-03T04:05:06Z',$result['facts'][0]['value']['scheduled_at']);
        $this->assertSame('Asia/Riyadh',$result['facts'][0]['value']['timezone']);
        $this->assertSame('TAKEN',$result['facts'][0]['value']['status']);
        $this->assertNull($result['facts'][0]['value']['actual_intake_at']);
        $this->assertArrayNotHasKey('id',$result['facts'][0]['value']);
        $this->assertStringNotContainsString('private reason',json_encode($result['facts']));
    }

    public function test_reminder_delivery_is_separate_from_dose_status_and_empty_results_are_findings(): void
    {
        $row=new DoseReminder; $row->setRawAttributes(['id'=>2,'dose_occurrence_id'=>3,'reminder_type'=>'DOSE_DUE','status'=>'SENT','scheduled_for'=>'2026-02-03 04:05:06','sent_at'=>'2026-02-03 04:06:07','recipient_account_id'=>99,'last_error'=>'secret','related_occurrence_status'=>'DUE'],true);
        $builder=app(AssistantMedicationFactBuilder::class);
        $fact=$builder->reminders(['records'=>new Collection([$row]),'total_count'=>1],self::REQUEST_ID)['facts'][0];
        $this->assertSame('SENT',$fact['value']['reminder_status']); $this->assertSame('DUE',$fact['value']['related_occurrence_status']);
        $this->assertArrayNotHasKey('status',$fact['value']); $this->assertArrayNotHasKey('recipient_account_id',$fact['value']);
        $empty=$builder->occurrences(['records'=>new Collection(),'total_count'=>0],self::REQUEST_ID);
        $this->assertSame('no_occurrences_in_period',$empty['facts'][0]['value']['code']);
        $this->assertSame(0,$empty['total_count']);
    }

    public function test_schedule_result_caps_facts_at_ten_and_reports_counts_and_truncation(): void
    {
        $base=new MedicationScheduleSnapshot(1,1,'X',null,'1','mg','oral','daily',null,['08:00'],[],'Asia/Aden','2026-01-01',null);
        $items=[]; for($i=0;$i<12;$i++) $items[]=new MedicationScheduleSnapshot($i+1,1,'M'.$i,null,'1','mg','oral','daily',null,['08:00'],[],'Asia/Aden','2026-01-01',null);
        $result=app(AssistantMedicationFactBuilder::class)->schedules($items,self::REQUEST_ID);
        $this->assertCount(10,$result['facts']); $this->assertSame(12,$result['total_count']); $this->assertSame(10,$result['returned_count']); $this->assertTrue($result['truncated']);
        $this->assertSame('M0',$result['facts'][0]['value']['medication_name']);
    }
}
