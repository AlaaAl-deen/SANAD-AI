<?php

namespace Tests\Unit\Modules\Intelligence;

use App\Modules\Intelligence\Application\AssistantQueryPlanValidator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class AssistantQueryPlanValidatorTest extends TestCase
{
    public function test_valid_allowlisted_plan_is_returned_without_expansion(): void
    {
        $plan = ['status'=>'planned','query_type'=>'latest_reading','metric'=>'blood_pressure','start_date'=>null,'end_date'=>null];
        $validated = app(AssistantQueryPlanValidator::class)->validate($plan,['message'=>'ما آخر قراءة ضغط؟'],'Asia/Aden');
        $this->assertSame(['query_type'=>'latest_reading','metric'=>'blood_pressure','start_date'=>null,'end_date'=>null],$validated);
    }

    public function test_unknown_fields_query_and_metrics_are_rejected(): void
    {
        $validator = app(AssistantQueryPlanValidator::class);
        foreach ([
            ['status'=>'planned','query_type'=>'sql','metric'=>'blood_pressure','start_date'=>null,'end_date'=>null],
            ['status'=>'planned','query_type'=>'statistics','metric'=>'oxygen','start_date'=>null,'end_date'=>null],
            ['status'=>'planned','query_type'=>'statistics','metric'=>'blood_glucose','start_date'=>null,'end_date'=>null,'limit'=>999],
        ] as $plan) {
            try { $validator->validate($plan,['message'=>'سؤال'],'Asia/Aden'); $this->fail('Invalid plan was accepted.'); }
            catch (ValidationException) { $this->assertTrue(true); }
        }
    }

    public function test_explicit_range_must_match_and_stay_within_supported_dates(): void
    {
        $validator=app(AssistantQueryPlanValidator::class);
        $base=['status'=>'planned','query_type'=>'period_readings','metric'=>'blood_glucose'];
        $input=['message'=>'القراءات','start_date'=>'2026-11-01','end_date'=>'2026-11-07'];
        $this->assertSame('period_readings',$validator->validate([...$base,'start_date'=>'2026-11-01','end_date'=>'2026-11-07'],$input,'Asia/Aden')['query_type']);
        foreach ([
            [...$base,'start_date'=>'2026-10-31','end_date'=>'2026-11-07'],
            [...$base,'start_date'=>'2026-08-01','end_date'=>'2026-11-01'],
            [...$base,'start_date'=>'2026-11-01','end_date'=>'2026-11-99'],
        ] as $plan) {
            try { $validator->validate($plan,$input,'Asia/Aden'); $this->fail('Invalid date plan was accepted.'); }
            catch (ValidationException) { $this->assertTrue(true); }
        }
    }

    public function test_medication_plans_require_null_metric_and_return_normalized_shape(): void
    {
        $validator = app(AssistantQueryPlanValidator::class);
        foreach (['medication_list','medication_schedule','dose_occurrence_history','upcoming_occurrences','medication_reminder_status'] as $type) {
            $this->assertSame(['query_type'=>$type,'metric'=>null,'start_date'=>null,'end_date'=>null], $validator->validate(
                ['status'=>'planned','query_type'=>$type,'metric'=>null,'start_date'=>null,'end_date'=>null], ['message'=>'ما مواعيد الدواء؟'], 'Asia/Aden'));
        }
        try {
            $validator->validate(['status'=>'planned','query_type'=>'medication_list','metric'=>'blood_pressure','start_date'=>null,'end_date'=>null], ['message'=>'الأدوية'], 'Asia/Aden');
            $this->fail('Medication metric was accepted.');
        } catch (ValidationException) { $this->assertTrue(true); }
    }
}
