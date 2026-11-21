<?php

namespace App\Modules\MedicationManagement\Http\Requests;

use App\Modules\MedicationManagement\Http\Requests\Concerns\MedicationRequestValidation;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateMedicationRequest extends FormRequest
{
    use MedicationRequestValidation;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->dosageRules(false);
    }
}
