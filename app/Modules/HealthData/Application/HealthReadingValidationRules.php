<?php

namespace App\Modules\HealthData\Application;

use Illuminate\Validation\Rule;

/** Shared validation rules for health-reading HTTP and non-HTTP entry points. */
final class HealthReadingValidationRules
{
    public static function pressureValues(): array
    {
        return [
            'systolic' => ['required', 'integer', 'min:1', 'max:65535'],
            'diastolic' => ['required', 'integer', 'min:1', 'max:65535'],
            'pulse' => ['nullable', 'integer', 'min:1', 'max:65535'],
        ];
    }

    public static function glucoseValues(): array
    {
        return [
            'value' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'unit' => ['required', Rule::in(['mg/dL', 'mmol/L'])],
            'context' => ['nullable', Rule::in(['fasting', 'after_meal', 'random', 'unspecified'])],
        ];
    }

    public static function pressureStore(): array
    {
        return self::pressureValues() + [
            'measured_at' => ['required', 'string', 'max:25'],
            'measured_at_timezone' => ['required', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    public static function glucoseStore(): array
    {
        return self::glucoseValues() + [
            'measured_at' => ['required', 'string', 'max:25'],
            'measured_at_timezone' => ['required', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    public static function pressureCorrection(): array
    {
        return [
            'systolic' => ['sometimes', 'required', 'integer', 'min:1', 'max:65535'],
            'diastolic' => ['sometimes', 'required', 'integer', 'min:1', 'max:65535'],
            'pulse' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:65535'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }

    public static function glucoseCorrection(): array
    {
        return [
            'value' => ['sometimes', 'required', 'numeric', 'gt:0', 'decimal:0,3'],
            'unit' => ['sometimes', 'required', Rule::in(['mg/dL', 'mmol/L'])],
            'context' => ['sometimes', 'required', Rule::in(['fasting', 'after_meal', 'random', 'unspecified'])],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }
}
