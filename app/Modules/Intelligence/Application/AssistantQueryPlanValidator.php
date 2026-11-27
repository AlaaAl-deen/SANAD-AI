<?php

namespace App\Modules\Intelligence\Application;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;

final class AssistantQueryPlanValidator
{
    public function validate(array $plan, array $input, string $timezone): array
    {
        $healthTypes = ['latest_reading','period_readings','statistics'];
        $medicationTypes = ['medication_list','medication_schedule','dose_occurrence_history','upcoming_occurrences','medication_reminder_status'];
        $type = $plan['query_type'] ?? null;
        $isHealth = in_array($type, $healthTypes, true);
        $isMedication = in_array($type, $medicationTypes, true);
        if (array_diff(array_keys($plan), ['status','query_type','metric','start_date','end_date']) !== []
            || ($plan['status'] ?? null) !== 'planned'
            || (! $isHealth && ! $isMedication)
            || ($isHealth && ! in_array($plan['metric'] ?? null, ['blood_pressure','blood_glucose'], true))
            || ($isMedication && ($plan['metric'] ?? null) !== null)) {
            throw ValidationException::withMessages(['message' => 'تعذر تحديد نوع السؤال بأمان.']);
        }
        $start = $plan['start_date'] ?? null; $end = $plan['end_date'] ?? null;
        foreach ([$start,$end] as $date) {
            if ($date !== null && (! is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1)) {
                throw ValidationException::withMessages(['message' => 'نطاق التاريخ غير صالح.']);
            }
        }
        if (isset($input['start_date']) && ($start !== $input['start_date'] || $end !== $input['end_date'])) {
            throw ValidationException::withMessages(['message' => 'نطاق التاريخ غير صالح.']);
        }
        if (($start === null) !== ($end === null)) {
            throw ValidationException::withMessages(['message' => 'نطاق التاريخ غير صالح.']);
        }
        if ($start !== null) {
            $zone = new DateTimeZone($timezone);
            foreach ([$start,$end] as $day) {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, $zone);
                $err = DateTimeImmutable::getLastErrors();
                if ($date === false || $date->format('Y-m-d') !== $day || ($err !== false && ($err['warning_count'] || $err['error_count']))) {
                    throw ValidationException::withMessages(['message' => 'نطاق التاريخ غير صالح.']);
                }
            }
            $today = new DateTimeImmutable('today', $zone);
            $a = new DateTimeImmutable($start, $zone); $b = new DateTimeImmutable($end, $zone);
            if ($a > $b || $b > $today || (int)$a->diff($b)->format('%a') > 89) {
                throw ValidationException::withMessages(['message' => 'نطاق التاريخ يتجاوز الحدود المسموحة.']);
            }
        }
        return ['query_type'=>$type,'metric'=>$isHealth ? $plan['metric'] : null,'start_date'=>$start,'end_date'=>$end];
    }
}
