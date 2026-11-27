<?php

namespace Tests\Feature\MedicationAdherence;

use App\Models\User;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\MedicationAdherence\Application\AssistantMedicationReadService;
use App\Modules\MedicationAdherence\Models\DoseOccurrence;
use App\Modules\MedicationAdherence\Models\DoseReminder;
use App\Modules\MedicationManagement\Models\MedicationSchedule;
use App\Modules\MedicationManagement\Models\PatientMedication;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Carbon\CarbonImmutable;
use Mockery;
use Tests\TestCase;

final class AssistantMedicationReadServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_occurrence_window_is_half_open_patient_scoped_newest_first_and_counted_before_limit(): void
    {
        [$actor,$patient,$medication,$schedule]=$this->fixture();
        $this->grantSelf($actor,$patient);
        foreach ([['2026-11-18 23:59:59',1],['2026-11-19 00:00:00',2],['2026-11-19 00:00:01',3],['2026-11-20 00:00:00',4]] as [$at,$systolic]) {
            $this->occurrence($patient->id,$medication,$schedule->id,$at,'DUE');
        }
        $other=User::factory()->create(); $otherProfile=PersonalProfile::query()->create(['user_id'=>$other->id,'full_name'=>'Synthetic Other','date_of_birth'=>'1980-01-01','gender'=>'female','profile_completion_status'=>'complete']);
        $otherPatient=PatientProfile::query()->create(['personal_profile_id'=>$otherProfile->id,'patient_number'=>'OTHER'.str_pad((string)$other->id,5,'0',STR_PAD_LEFT),'created_by_user_id'=>$other->id]);
        $otherMedication=$this->medication($other,$otherPatient->id); $otherSchedule=$otherMedication->schedule;
        $this->occurrence($otherPatient->id,$otherMedication,$otherSchedule->id,'2026-11-19 12:00:00','TAKEN');

        $result=app(AssistantMedicationReadService::class)->occurrences($actor,$patient->id,new \DateTimeImmutable('2026-11-19 00:00:00',new \DateTimeZone('UTC')),new \DateTimeImmutable('2026-11-20 00:00:00',new \DateTimeZone('UTC')));
        $this->assertSame(2,$result['total_count']);
        $this->assertSame(['2026-11-19 00:00:01','2026-11-19 00:00:00'],$result['records']->pluck('scheduled_at')->map(fn($date)=>$date->format('Y-m-d H:i:s'))->all());
        $this->assertFalse($result['truncated']);
    }

    public function test_upcoming_occurrences_use_aden_window_and_nearest_first_without_mutations(): void
    {
        [$actor,$patient,$medication,$schedule]=$this->fixture(); $this->grantSelf($actor,$patient);
        $this->travelTo(CarbonImmutable::parse('2026-11-19 10:00:00.500000', 'Asia/Aden'));
        $this->occurrence($patient->id,$medication,$schedule->id,'2026-11-19 06:59:59','DUE');
        $this->occurrence($patient->id,$medication,$schedule->id,'2026-11-19 07:00:00','SCHEDULED');
        $this->occurrence($patient->id,$medication,$schedule->id,'2026-11-19 07:00:01','SCHEDULED');
        $this->occurrence($patient->id,$medication,$schedule->id,'2026-11-20 01:00:00','SCHEDULED');
        $this->occurrence($patient->id,$medication,$schedule->id,'2026-11-26 21:00:00','SCHEDULED');
        $before=DoseOccurrence::query()->count();
        $result=app(AssistantMedicationReadService::class)->upcomingOccurrences($actor,$patient->id);
        $this->assertSame(2,$result['total_count']);
        $this->assertSame(['2026-11-19 07:00:01','2026-11-20 01:00:00'],$result['records']->pluck('scheduled_at')->map(fn($date)=>$date->format('Y-m-d H:i:s'))->all());
        $this->assertSame($before,DoseOccurrence::query()->count());
    }

    public function test_reminder_query_uses_scheduled_for_and_returns_related_dose_status(): void
    {
        [$actor,$patient,$medication,$schedule]=$this->fixture(); $this->grantSelf($actor,$patient);
        $dose=$this->occurrence($patient->id,$medication,$schedule->id,'2026-11-19 12:00:00','DUE');
        DoseReminder::query()->forceCreate(['dose_occurrence_id'=>$dose->id,'reminder_type'=>'DOSE_DUE','scheduled_for'=>'2026-11-19 12:05:00','status'=>'SENT','sent_at'=>'2026-11-19 12:05:01']);
        $result=app(AssistantMedicationReadService::class)->reminders($actor,$patient->id,new \DateTimeImmutable('2026-11-19 12:00:00',new \DateTimeZone('UTC')),new \DateTimeImmutable('2026-11-19 13:00:00',new \DateTimeZone('UTC')));
        $this->assertSame(1,$result['total_count']);
        $this->assertSame('SENT',$result['records'][0]->status);
        $this->assertSame('DUE',$result['records'][0]->related_occurrence_status);
    }

    public function test_occurrence_result_is_capped_at_ten_after_exact_count_and_newest_ordering(): void
    {
        [$actor,$patient,$medication,$schedule]=$this->fixture(); $this->grantSelf($actor,$patient);
        for ($second=0; $second<12; $second++) {
            $this->occurrence($patient->id,$medication,$schedule->id,'2026-11-19 00:00:'.str_pad((string)$second,2,'0',STR_PAD_LEFT),'SCHEDULED');
        }
        $result=app(AssistantMedicationReadService::class)->occurrences($actor,$patient->id,new \DateTimeImmutable('2026-11-19 00:00:00',new \DateTimeZone('UTC')),new \DateTimeImmutable('2026-11-19 00:01:00',new \DateTimeZone('UTC')));
        $this->assertSame(12,$result['total_count']);
        $this->assertCount(AssistantMedicationReadService::MAX_RESULTS,$result['records']);
        $this->assertTrue($result['truncated']);
        $this->assertSame('2026-11-19 00:00:11',$result['records']->first()->scheduled_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-19 00:00:02',$result['records']->last()->scheduled_at->format('Y-m-d H:i:s'));
    }

    public function test_reminders_are_half_open_and_filtered_by_scheduled_time_not_delivery_time(): void
    {
        [$actor,$patient,$medication,$schedule]=$this->fixture(); $this->grantSelf($actor,$patient);
        foreach ([
            ['2026-11-19 11:59:59','2026-11-19 12:30:00'],
            ['2026-11-19 12:00:00','2026-11-19 13:30:00'],
            ['2026-11-19 12:59:59','2026-11-19 13:30:00'],
            ['2026-11-19 13:00:00','2026-11-19 12:30:00'],
        ] as $index => [$scheduledFor,$sentAt]) {
            $dose=$this->occurrence($patient->id,$medication,$schedule->id,'2026-11-19 14:00:0'.$index,'DUE');
            DoseReminder::query()->forceCreate(['dose_occurrence_id'=>$dose->id,'reminder_type'=>'DOSE_DUE','scheduled_for'=>$scheduledFor,'status'=>'SENT','sent_at'=>$sentAt]);
        }
        $result=app(AssistantMedicationReadService::class)->reminders($actor,$patient->id,new \DateTimeImmutable('2026-11-19 12:00:00',new \DateTimeZone('UTC')),new \DateTimeImmutable('2026-11-19 13:00:00',new \DateTimeZone('UTC')));
        $this->assertSame(2,$result['total_count']);
        $this->assertSame(['2026-11-19 12:59:59','2026-11-19 12:00:00'],$result['records']->pluck('scheduled_for')->map(fn($date)=>$date->format('Y-m-d H:i:s'))->all());
    }

    public function test_invalid_bounds_and_access_service_failure_fail_closed(): void
    {
        [$actor,$patient]=$this->fixture();
        $access=Mockery::mock(PatientDataAccessContract::class);
        $access->shouldReceive('allowsPatientSelfAccess')->once()->andReturnFalse();
        $access->shouldReceive('allowsCaregiverPermission')->once()->andThrow(new \RuntimeException());
        $service=new AssistantMedicationReadService($access);
        try { $service->occurrences($actor,$patient->id,new \DateTimeImmutable('2026-01-02'),new \DateTimeImmutable('2026-01-01')); $this->fail('Unauthorized read was allowed.'); }
        catch (AuthorizationException) { $this->assertTrue(true); }
        $access=Mockery::mock(PatientDataAccessContract::class);
        $access->shouldReceive('allowsPatientSelfAccess')->once()->andReturnTrue();
        $service=new AssistantMedicationReadService($access);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->occurrences($actor,$patient->id,new \DateTimeImmutable('2026-01-02'),new \DateTimeImmutable('2026-01-01'));
    }

    private function fixture(): array
    {
        $actor=User::factory()->create();
        $personal=PersonalProfile::query()->create(['user_id'=>$actor->id,'full_name'=>'Synthetic Patient','date_of_birth'=>'1980-01-01','gender'=>'female','profile_completion_status'=>'complete']);
        $patient=PatientProfile::query()->create(['personal_profile_id'=>$personal->id,'patient_number'=>'S'.str_pad((string)$actor->id,8,'0',STR_PAD_LEFT),'created_by_user_id'=>$actor->id]);
        $medication=$this->medication($actor,$patient->id);
        return [$actor,$patient,$medication,$medication->schedule];
    }

    private function medication(User $actor,int $patientId): PatientMedication
    {
        $med=PatientMedication::query()->forceCreate(['patient_id'=>$patientId,'medication_name'=>'Synthetic medication','strength'=>null,'dosage_value'=>'1.0000','dosage_unit'=>'tablet','route'=>'oral','start_date'=>'2026-01-01','end_date'=>null,'prescription_source'=>'physician','prescription_source_details'=>null,'instructions'=>null,'status'=>'ACTIVE','created_by'=>$actor->id]);
        MedicationSchedule::query()->forceCreate(['patient_medication_id'=>$med->id,'frequency_type'=>'daily','frequency_interval'=>null,'scheduled_times'=>['08:00'],'scheduled_days'=>[],'timezone'=>'Asia/Aden','effective_start_date'=>'2026-01-01','effective_end_date'=>null]);
        return $med->fresh('schedule');
    }

    private function occurrence(int $patientId,PatientMedication $med,int $scheduleId,string $at,string $status): DoseOccurrence
    {
        return DoseOccurrence::query()->forceCreate(['patient_profile_id'=>$patientId,'medication_id'=>$med->id,'medication_schedule_id'=>$scheduleId,'scheduled_at'=>$at,'timezone'=>'Asia/Aden','grace_period_minutes'=>120,'medication_name_snapshot'=>'Synthetic medication','medication_strength_snapshot'=>null,'dosage_value_snapshot'=>'1.0000','dosage_unit_snapshot'=>'tablet','route_snapshot'=>'oral','status'=>$status]);
    }

    private function grantSelf(User $actor,PatientProfile $patient): void
    {
        $access=Mockery::mock(PatientDataAccessContract::class);
        $access->shouldReceive('allowsPatientSelfAccess')->andReturnTrue();
        $this->app->instance(PatientDataAccessContract::class,$access);
    }
}
