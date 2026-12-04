<?php

namespace App\Modules\Intelligence\Http\Requests;

use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Throwable;

final class AssistantConversationRequest extends FormRequest
{
    private const INPUT_FIELDS = ['message', 'start_date', 'end_date', 'timezone', 'context_token'];

    public function authorize(): bool
    {
        $principal = $this->user();
        $patientProfile = filter_var($this->route('patientProfile'), FILTER_VALIDATE_INT);

        if ($principal === null || $patientProfile === false || $patientProfile < 1) {
            return false;
        }

        try {
            $access = app(PatientDataAccessContract::class);
            if ($access->allowsPatientSelfAccess($principal, $patientProfile)) {
                return true;
            }

            foreach ([
                PermissionGroup::HealthDataView,
                PermissionGroup::MedicationsManage,
                PermissionGroup::MedicationAdherenceManage,
            ] as $permission) {
                if ($access->allowsCaregiverPermission($principal, $patientProfile, $permission)) {
                    return true;
                }
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    protected function prepareForValidation(): void
    {
        $message = $this->input('message');
        if (is_string($message)) {
            $this->merge(['message' => trim($message)]);
        }
    }

    public function rules(): array
    {
        return [
            'message' => self::messageRules(),
            'start_date' => ['sometimes', 'required_with:end_date', 'string', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'required_with:start_date', 'string', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'timezone' => ['sometimes', 'string', 'max:64'],
            'context_token' => ['sometimes', 'string', 'max:2048'],
        ];
    }

    /** Reused by Telegram, which feeds the same validated assistant input contract. */
    public static function messageRules(): array
    {
        return ['required', 'string', 'max:1000', 'regex:/\p{Arabic}/u'];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (array_diff(array_keys($this->all()), self::INPUT_FIELDS) !== []) {
                $validator->errors()->add('request', 'The request contains unsupported fields.');
            }

            $hasStart = array_key_exists('start_date', $this->all());
            $hasEnd = array_key_exists('end_date', $this->all());
            $zoneName = $this->input('timezone', config('services.intelligence.assistant_timezone', 'Asia/Aden'));
            if (! is_string($zoneName) || ! in_array($zoneName, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
                $validator->errors()->add('timezone', 'The selected timezone is invalid.');
                return;
            }
            if ($hasStart !== $hasEnd) {
                $validator->errors()->add(
                    $hasStart ? 'end_date' : 'start_date',
                    'Both start_date and end_date must be supplied together.',
                );

                return;
            }

            if (! $hasStart) {
                return;
            }

            $start = $this->input('start_date');
            $end = $this->input('end_date');
            if (! is_string($start) || ! is_string($end)
                || $validator->errors()->has('start_date') || $validator->errors()->has('end_date')) {
                return;
            }

            $zone = new DateTimeZone($zoneName);
            $startDate = DateTimeImmutable::createFromFormat('!Y-m-d', $start, $zone);
            $endDate = DateTimeImmutable::createFromFormat('!Y-m-d', $end, $zone);
            if ($startDate === false || $endDate === false) {
                return;
            }

            $today = new DateTimeImmutable('today', $zone);
            if ($endDate > $today) $validator->errors()->add('end_date', 'Future dates are not allowed.');
            if ((int) $startDate->diff($endDate)->format('%a') > 89) {
                $validator->errors()->add('end_date', 'The selected date range must not exceed 90 days.');
            }
        });
    }
}
