<?php

namespace Tests\Unit\Modules\Intelligence;

use App\Modules\Intelligence\Application\AnalyticsOperationPlanValidator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class AnalyticsOperationPlanValidatorTest extends TestCase
{
    public function test_validates_operation_plan_with_unique_periods_and_operations(): void
    {
        $plan=['status'=>'planned','plan_type'=>'analytics_operations','query_type'=>null,'metric'=>null,'start_date'=>null,'end_date'=>null,
            'periods'=>[['period_id'=>'p1','start_date'=>'2026-11-01','end_date'=>'2026-11-07']],
            'operations'=>[['operation_id'=>'op1','operation'=>'aggregate','metric'=>'blood_glucose','period_id'=>'p1']]];
        $result=app(AnalyticsOperationPlanValidator::class)->validate($plan,[],'Asia/Riyadh','2026-11-30');
        $this->assertSame('analytics_operations',$result['variant']);
        $this->assertCount(1,$result['operations']);
    }

    public function test_rejects_unreferenced_period_and_unknown_operation_before_retrieval(): void
    {
        $plan=['status'=>'planned','plan_type'=>'analytics_operations','query_type'=>null,'metric'=>null,'start_date'=>null,'end_date'=>null,
            'periods'=>[['period_id'=>'p1','start_date'=>'2026-11-01','end_date'=>'2026-11-07'],['period_id'=>'p2','start_date'=>'2026-11-08','end_date'=>'2026-11-10']],
            'operations'=>[['operation_id'=>'op1','operation'=>'not_supported','metric'=>'blood_glucose','period_id'=>'p1']]];
        try { app(AnalyticsOperationPlanValidator::class)->validate($plan,[],'Asia/Riyadh','2026-11-30'); $this->fail('Expected invalid plan rejection.'); }
        catch (ValidationException) { $this->assertTrue(true); }
    }

    public function test_comparison_periods_must_have_equal_elapsed_utc_duration(): void
    {
        $plan=['status'=>'planned','plan_type'=>'analytics_operations','query_type'=>null,'metric'=>null,'start_date'=>null,'end_date'=>null,
            'periods'=>[['period_id'=>'base','start_date'=>'2026-03-22','end_date'=>'2026-03-28'],['period_id'=>'current','start_date'=>'2026-03-29','end_date'=>'2026-04-04']],
            'operations'=>[['operation_id'=>'op1','operation'=>'comparison','metric'=>'blood_glucose','baseline_period_id'=>'base','comparison_period_id'=>'current']]];
        try { app(AnalyticsOperationPlanValidator::class)->validate($plan,[],'Europe/Berlin','2026-11-30'); $this->fail('Expected unequal elapsed windows to be rejected.'); }
        catch (ValidationException) { $this->assertTrue(true); }
    }

    public function test_weekly_glucose_comparison_gets_as_of_aligned_window_policy_only_for_asia_aden(): void
    {
        $plan=['status'=>'planned','plan_type'=>'analytics_operations','query_type'=>null,'metric'=>null,'start_date'=>null,'end_date'=>null,
            'periods'=>[['period_id'=>'base','start_date'=>'2026-11-14','end_date'=>'2026-11-18'],['period_id'=>'current','start_date'=>'2026-11-21','end_date'=>'2026-11-25']],
            'operations'=>[['operation_id'=>'week_compare','operation'=>'comparison','metric'=>'blood_glucose','baseline_period_id'=>'base','comparison_period_id'=>'current']]];
        $result=app(AnalyticsOperationPlanValidator::class)->validate($plan,[],'Asia/Aden','2026-11-25');
        $this->assertSame([
            'type'=>'weekly_glucose_as_of_aligned',
            'baseline_period_id'=>'base',
            'current_period_id'=>'current',
        ],$result['window_policy']);

        try {
            app(AnalyticsOperationPlanValidator::class)->validate($plan,[],'Asia/Riyadh','2026-11-25');
            $this->fail('Weekly glucose comparisons outside Asia/Aden must be rejected before retrieval.');
        } catch (ValidationException) { $this->assertTrue(true); }
    }

    public function test_weekly_comparison_window_policy_rejects_extra_operations_sharing_its_periods(): void
    {
        $plan=['status'=>'planned','plan_type'=>'analytics_operations','query_type'=>null,'metric'=>null,'start_date'=>null,'end_date'=>null,
            'periods'=>[['period_id'=>'base','start_date'=>'2026-11-14','end_date'=>'2026-11-18'],['period_id'=>'current','start_date'=>'2026-11-21','end_date'=>'2026-11-25']],
            'operations'=>[
                ['operation_id'=>'week_compare','operation'=>'comparison','metric'=>'blood_glucose','baseline_period_id'=>'base','comparison_period_id'=>'current'],
                ['operation_id'=>'current_average','operation'=>'aggregate','metric'=>'blood_glucose','period_id'=>'current'],
            ]];
        try {
            app(AnalyticsOperationPlanValidator::class)->validate($plan,[],'Asia/Aden','2026-11-25');
            $this->fail('Comparison-specific windows must not change ordinary operation windows.');
        } catch (ValidationException) { $this->assertTrue(true); }
    }
}
