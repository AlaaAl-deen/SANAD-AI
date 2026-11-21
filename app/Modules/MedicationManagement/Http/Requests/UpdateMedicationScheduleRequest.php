<?php

namespace App\Modules\MedicationManagement\Http\Requests;

use App\Modules\MedicationManagement\Application\MedicationScheduleRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

final class UpdateMedicationScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['scheduled_times', 'scheduled_days'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => array_values(array_filter(array_map('trim', explode(',', $this->input($field))), static fn (string $value): bool => $value !== ''))]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'frequency_type' => ['required', 'string'],
            'frequency_interval' => ['nullable', 'integer'],
            'scheduled_times' => ['required', 'array'],
            'scheduled_days' => ['nullable', 'array'],
            'timezone' => ['required', 'string'],
            'effective_start_date' => ['required', 'date'],
            'effective_end_date' => ['nullable', 'date'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            try {
                MedicationScheduleRules::validate($this->except('reason'));
            } catch (ValidationException $exception) {
                foreach ($exception->errors() as $field => $messages) {
                    foreach ($messages as $message) {
                        $validator->errors()->add($field, $message);
                    }
                }
            }
        });
    }
}
