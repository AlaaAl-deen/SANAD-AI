<?php

namespace App\Modules\Intelligence\Http\Requests;

use DateTimeZone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class AnalyticsRequest extends FormRequest
{
    private const INPUT_FIELDS = ['period', 'timezone', 'start_date', 'end_date', 'include_comparison'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'period' => ['required', 'string', Rule::in(['7d', '30d', '90d', 'custom'])],
            'timezone' => ['required', 'string', Rule::in(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC))],
            'start_date' => ['sometimes', 'nullable', 'required_if:period,custom', 'string', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'nullable', 'required_if:period,custom', 'string', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'include_comparison' => [
                'sometimes',
                static function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value !== true && $value !== false) {
                        $fail('The include_comparison field must be a boolean.');
                    }
                },
            ],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            if (array_diff(array_keys($this->all()), self::INPUT_FIELDS) !== []) {
                $validator->errors()->add('request', 'The request contains unsupported fields.');
            }

            if ($this->input('period') !== 'custom'
                && (($this->input('start_date') !== null) || ($this->input('end_date') !== null))) {
                $validator->errors()->add('period', 'Preset periods do not accept custom dates.');
            }
        });
    }
}
