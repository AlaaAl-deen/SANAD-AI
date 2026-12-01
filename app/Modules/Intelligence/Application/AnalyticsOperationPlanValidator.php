<?php

namespace App\Modules\Intelligence\Application;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;

/** Revalidates every planner supplied V2 period and operation before retrieval. */
final class AnalyticsOperationPlanValidator
{
    public function validate(array $plan, array $input, string $timezone, string $asOf): array
    {
        $fail = static fn () => throw ValidationException::withMessages(['message' => 'تعذر تحديد التحليل المطلوب بأمان.']);
        if (($plan['status'] ?? null) !== 'planned') $fail();
        if (($plan['plan_type'] ?? null) === 'legacy') {
            if (($plan['periods'] ?? null) !== [] || ($plan['operations'] ?? null) !== []) $fail();
            return ['variant' => 'legacy', ...$this->legacy($plan, $input, $timezone)];
        }
        $keys = ['status','plan_type','query_type','metric','start_date','end_date','periods','operations'];
        if (array_diff(array_keys($plan), $keys) !== [] || ($plan['plan_type'] ?? null) !== 'analytics_operations'
            || ($plan['query_type'] ?? null) !== null || ($plan['metric'] ?? null) !== null
            || ($plan['start_date'] ?? null) !== null || ($plan['end_date'] ?? null) !== null
            || count($plan['operations'] ?? []) < 1 || count($plan['operations']) > 8
            || count($plan['periods'] ?? []) < 1 || count($plan['periods']) > 4) $fail();
        $zone = new DateTimeZone($timezone); $today = new DateTimeImmutable($asOf, $zone);
        $periods = []; $idPattern = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/D';
        $matchedExplicitRange = false;
        foreach ($plan['periods'] as $period) {
            if (! is_array($period) || array_diff(array_keys($period), ['period_id','start_date','end_date']) !== []
                || ! is_string($period['period_id'] ?? null) || preg_match($idPattern, $period['period_id']) !== 1
                || isset($periods[$period['period_id']])) $fail();
            $start = $this->date($period['start_date'] ?? null, $zone); $end = $this->date($period['end_date'] ?? null, $zone);
            if ($start > $end || $end > $today || $start->diff($end)->days > 89) $fail();
            if (isset($input['start_date']) && $period['start_date'] === $input['start_date'] && $period['end_date'] === $input['end_date']) $matchedExplicitRange = true;
            $periods[$period['period_id']] = ['period_id'=>$period['period_id'], 'start_date'=>$period['start_date'], 'end_date'=>$period['end_date']];
        }
        if (isset($input['start_date']) && ! $matchedExplicitRange) $fail();
        $operations=[]; $seen=[]; $referenced=[];
        foreach ($plan['operations'] as $operation) {
            if (! is_array($operation) || ! is_string($operation['operation_id'] ?? null)
                || preg_match($idPattern, $operation['operation_id']) !== 1 || isset($seen[$operation['operation_id']])) $fail();
            $seen[$operation['operation_id']] = true;
            if (! in_array($operation['metric'] ?? null, ['blood_glucose','blood_pressure'], true)) $fail();
            if (($operation['operation'] ?? null) === 'comparison') {
                if (array_diff(array_keys($operation), ['operation_id','operation','metric','baseline_period_id','comparison_period_id']) !== []) $fail();
                $a=$periods[$operation['baseline_period_id'] ?? ''] ?? null; $b=$periods[$operation['comparison_period_id'] ?? ''] ?? null;
                if ($a === null || $b === null || $a['end_date'] >= $b['start_date']) $fail();
                $daysA=$this->date($a['end_date'],$zone)->diff($this->date($a['start_date'],$zone))->days;
                $daysB=$this->date($b['end_date'],$zone)->diff($this->date($b['start_date'],$zone))->days;
                if ($daysA !== $daysB || $this->elapsedWindowSeconds($a,$zone) !== $this->elapsedWindowSeconds($b,$zone)) $fail();
                $referenced[$a['period_id']]=$referenced[$b['period_id']]=true;
            } else {
                if (array_diff(array_keys($operation), ['operation_id','operation','metric','period_id']) !== []
                    || ! in_array($operation['operation'] ?? null, ['aggregate','extrema','daily_series','missing_days'], true)
                    || ! isset($periods[$operation['period_id'] ?? ''])) $fail();
                $referenced[$operation['period_id']]=true;
            }
            $operations[]=$operation;
        }
        if (count($referenced) !== count($periods)) $fail();
        $weeklyComparison = $this->weeklyGlucoseComparisonPolicy($operations, $periods, $asOf, $zone);
        if ($weeklyComparison !== null && ($timezone !== 'Asia/Aden' || count($operations) !== 1 || count($periods) !== 2)) $fail();
        return [
            'variant'=>'analytics_operations', 'periods'=>array_values($periods), 'operations'=>$operations,
            ...($weeklyComparison === null ? [] : ['window_policy'=>$weeklyComparison]),
        ];
    }

    /** @return array{type: string, baseline_period_id: string, current_period_id: string}|null */
    private function weeklyGlucoseComparisonPolicy(array $operations, array $periods, string $asOf, DateTimeZone $zone): ?array
    {
        $candidates = array_values(array_filter($operations, static fn (array $operation): bool =>
            ($operation['operation'] ?? null) === 'comparison' && ($operation['metric'] ?? null) === 'blood_glucose'
        ));
        foreach ($candidates as $operation) {
            $baseline = $periods[$operation['baseline_period_id'] ?? ''] ?? null;
            $current = $periods[$operation['comparison_period_id'] ?? ''] ?? null;
            if ($baseline === null || $current === null || $current['end_date'] !== $asOf) continue;

            $currentStart = $this->date($current['start_date'], $zone);
            $currentEnd = $this->date($current['end_date'], $zone);
            $baselineStart = $this->date($baseline['start_date'], $zone);
            $baselineEnd = $this->date($baseline['end_date'], $zone);
            if ($currentStart->format('w') === '6'
                && $baselineStart->format('Y-m-d') === $currentStart->modify('-7 days')->format('Y-m-d')
                && $baselineEnd->format('Y-m-d') === $currentEnd->modify('-7 days')->format('Y-m-d')) {
                return [
                    'type'=>'weekly_glucose_as_of_aligned',
                    'baseline_period_id'=>$baseline['period_id'],
                    'current_period_id'=>$current['period_id'],
                ];
            }
        }
        return null;
    }

    private function legacy(array $plan, array $input, string $timezone): array
    {
        return (new AssistantQueryPlanValidator)->validate([
            'status'=>$plan['status'] ?? null,'query_type'=>$plan['query_type'] ?? null,'metric'=>$plan['metric'] ?? null,
            'start_date'=>$plan['start_date'] ?? null,'end_date'=>$plan['end_date'] ?? null,
        ], $input, $timezone);
    }

    private function date(mixed $value, DateTimeZone $zone): DateTimeImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) throw ValidationException::withMessages(['message'=>'نطاق التاريخ غير صالح.']);
        $date=DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone); $errors=DateTimeImmutable::getLastErrors();
        if ($date === false || $date->format('Y-m-d') !== $value || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))) throw ValidationException::withMessages(['message'=>'نطاق التاريخ غير صالح.']);
        return $date;
    }

    private function elapsedWindowSeconds(array $period, DateTimeZone $zone): int
    {
        $start=$this->date($period['start_date'],$zone);
        $end=$this->date($period['end_date'],$zone)->modify('+1 day');
        return $end->getTimestamp()-$start->getTimestamp();
    }
}
