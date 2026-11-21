<?php

namespace App\Modules\MedicationManagement\Http\Requests\Concerns;

use App\Modules\MedicationManagement\Application\MedicationScheduleRules;
use Illuminate\Validation\ValidationException;

trait MedicationRequestValidation
{
    protected function dosageRules(bool $required): array
    {
        $presence = $required ? 'required' : 'sometimes';

        return [
            'medication_name' => [$presence, 'string', 'max:255'],
            'strength' => ['sometimes', 'nullable', 'string', 'max:120'],
            'dosage_value' => [$presence, 'numeric', 'gt:0', 'decimal:0,4', 'max:99999999.9999'],
            'dosage_unit' => [$presence, 'string', 'max:40', 'regex:/^[\pL\pNµμ%\/\.\-\s]{1,40}$/u'],
            'route' => [$presence, 'string', 'in:oral,topical,injection,inhalation,other'],
            'start_date' => [$presence, 'date'],
            'end_date' => ['sometimes', 'nullable', 'date'],
            'prescription_source' => [$presence, 'string', 'in:physician,hospital,clinic,other'],
            'prescription_source_details' => ['sometimes', 'nullable', 'string', 'max:255'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    protected function scheduleEnvelopeRules(bool $required): array
    {
        return ['schedule' => [$required ? 'required' : 'sometimes', 'array:frequency_type,frequency_interval,scheduled_times,scheduled_days,timezone,effective_start_date,effective_end_date']];
    }

    protected function validateScheduleInput(array $schedule, array $medication = []): void
    {
        try {
            $schedule = MedicationScheduleRules::validate($schedule);
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->getValidatorInstance()->errors()->add('schedule.'.$field, $message);
                }
            }

            return;
        }

        $startDate = $medication['start_date'] ?? null;
        $endDate = $medication['end_date'] ?? null;
        if ($startDate !== null && $schedule['effective_start_date'] < $startDate) {
            $this->getValidatorInstance()->errors()->add('schedule.effective_start_date', 'The schedule cannot begin before treatment starts.');
        }
        if ($endDate !== null && ($schedule['effective_end_date'] ?? null) !== null && $schedule['effective_end_date'] > $endDate) {
            $this->getValidatorInstance()->errors()->add('schedule.effective_end_date', 'The schedule cannot end after treatment ends.');
        }
        if ($endDate !== null && $schedule['effective_start_date'] > $endDate) {
            $this->getValidatorInstance()->errors()->add('schedule.effective_start_date', 'The schedule cannot begin after treatment ends.');
        }
    }
}
