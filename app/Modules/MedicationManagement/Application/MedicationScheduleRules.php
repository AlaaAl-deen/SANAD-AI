<?php

namespace App\Modules\MedicationManagement\Application;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MedicationScheduleRules
{
    public const FREQUENCIES = ['once_daily', 'twice_daily', 'three_times_daily', 'four_times_daily', 'every_n_hours', 'selected_days', 'custom_times'];

    public const WEEKDAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    public static function validate(array $schedule): array
    {
        $validator = Validator::make($schedule, [
            'frequency_type' => ['required', Rule::in(self::FREQUENCIES)],
            'frequency_interval' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'scheduled_times' => ['required', 'array', 'min:1', 'max:24'],
            'scheduled_times.*' => ['required', 'string', 'distinct', 'regex:/^(?:[01]\d|2[0-3]):[0-5]\d$/'],
            'scheduled_days' => ['nullable', 'array', 'max:7'],
            'scheduled_days.*' => ['required', Rule::in(self::WEEKDAYS), 'distinct'],
            'timezone' => ['required', 'string', 'timezone'],
            'effective_start_date' => ['required', 'date'],
            'effective_end_date' => ['nullable', 'date', 'after_or_equal:effective_start_date'],
        ]);

        $validator->after(function ($validator) use ($schedule): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $frequency = $schedule['frequency_type'];
            $count = count($schedule['scheduled_times']);
            $expected = match ($frequency) {
                'once_daily' => 1,
                'twice_daily' => 2,
                'three_times_daily' => 3,
                'four_times_daily' => 4,
                'every_n_hours', 'selected_days', 'custom_times' => null,
            };

            if ($expected !== null && $count !== $expected) {
                $validator->errors()->add('scheduled_times', 'The number of times must match the selected frequency.');
            }
            if ($frequency === 'every_n_hours' && (empty($schedule['frequency_interval']) || $count !== 1)) {
                $validator->errors()->add('frequency_interval', 'An interval and one explicit start time are required.');
            }
            if ($frequency !== 'every_n_hours' && ! empty($schedule['frequency_interval'])) {
                $validator->errors()->add('frequency_interval', 'Intervals are only valid for every-N-hours schedules.');
            }
            if ($frequency === 'selected_days' && empty($schedule['scheduled_days'])) {
                $validator->errors()->add('scheduled_days', 'Select at least one weekday.');
            }
            if ($frequency === 'every_n_hours' && ! empty($schedule['scheduled_days'])) {
                $validator->errors()->add('scheduled_days', 'Every-N-hours schedules cannot also specify weekdays.');
            }
        });

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return $validator->validated();
    }
}
