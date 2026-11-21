<?php

namespace App\Modules\MedicationManagement\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class MedicationLifecycleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['reason' => ['nullable', 'string', 'max:500']];
    }
}
