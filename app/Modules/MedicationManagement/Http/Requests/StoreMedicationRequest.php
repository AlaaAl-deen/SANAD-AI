<?php

namespace App\Modules\MedicationManagement\Http\Requests;

use App\Modules\MedicationManagement\Http\Requests\Concerns\MedicationRequestValidation;
use Illuminate\Foundation\Http\FormRequest;

final class StoreMedicationRequest extends FormRequest
{
    use MedicationRequestValidation;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $schedule = $this->input('schedule');
        if (! is_array($schedule)) {
            return;
        }
        foreach (['scheduled_times', 'scheduled_days'] as $field) {
            if (isset($schedule[$field]) && is_string($schedule[$field])) {
                $schedule[$field] = array_values(array_filter(array_map('trim', explode(',', $schedule[$field])), static fn (string $value): bool => $value !== ''));
            }
        }
        $this->merge(['schedule' => $schedule]);
    }

    public function rules(): array
    {
        return $this->dosageRules(true) + $this->scheduleEnvelopeRules(true);
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            if (is_array($this->input('schedule'))) {
                $this->validateScheduleInput($this->input('schedule'), $this->only(['start_date', 'end_date']));
            }
        });
    }
}
