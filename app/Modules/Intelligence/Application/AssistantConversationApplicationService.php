<?php

namespace App\Modules\Intelligence\Application;

use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\HealthData\Application\HealthReadingManager;
use App\Modules\Intelligence\Services\AssistantServiceClient;
use App\Modules\MedicationAdherence\Application\AssistantMedicationReadService;
use App\Modules\MedicationManagement\Contracts\MedicationScheduleReadContract;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Orchestrates one request-scoped assistant conversation over authorized facts. */
final class AssistantConversationApplicationService
{
    public function __construct(
        private readonly HealthReadingManager $access,
        private readonly AnalyticsReadingRepository $readings,
        private readonly AssistantServiceClient $client,
        private readonly AssistantQueryPlanValidator $plans,
        private readonly AssistantHealthFactBuilder $facts,
        private readonly AnalyticsApplicationService $analytics,
        private readonly AssistantFactBuilder $summaryFacts,
        private readonly PatientDataAccessContract $patientAccess,
        private readonly MedicationScheduleReadContract $medicationSchedules,
        private readonly AssistantMedicationReadService $medicationReads,
        private readonly AssistantMedicationFactBuilder $medicationFacts,
    ) {}

    /**
     * @param  array{message: string, start_date?: string, end_date?: string, timezone?: string}  $input
     * @return array<string, mixed>
     */
    public function receive(Authenticatable $principal, int $patientId, array $input): array
    {
        $id = (string) Str::uuid();
        $zoneName = $input['timezone'] ?? config('services.intelligence.assistant_timezone', 'Asia/Aden');
        $zone = new DateTimeZone($zoneName);
        $asOf = CarbonImmutable::now($zone)->toDateString();
        $context = ['timezone' => $zoneName, 'as_of' => $asOf];
        if (isset($input['start_date'])) {
            $context += ['period' => 'custom', 'start_date' => $input['start_date'], 'end_date' => $input['end_date']];
        }

        try {
            $plan = $this->client->plan(['request_id' => $id, 'question' => $input['message'], 'context' => $context]);
        } catch (Throwable) {
            return $this->safeFailure($id, 'unavailable', 'تعذر الوصول إلى المساعد حالياً. حاول مرة أخرى لاحقاً.');
        }

        if (($plan['status'] ?? null) !== 'planned') {
            return $this->safeFailure(
                $id,
                'unsupported_input',
                'لم أتمكن من تحديد نوع سؤال مدعوم بوضوح. أعد صياغة السؤال حول القراءات أو التحليلات أو الأدوية والجرعات والتذكيرات.',
            );
        }

        $query = $this->plans->validate($plan, $input, $zoneName);
        $queryType = $query['query_type'];

        // Medication lists have unresolved product semantics and must not be
        // reinterpreted as the currently effective schedule snapshot.
        if ($queryType === 'medication_list') {
            return $this->safeFailure(
                $id,
                'unsupported_input',
                'قائمة الأدوية غير متاحة حالياً. يمكنني المساعدة في جدول دواء محدد أو سجل الجرعات والتذكيرات.',
            );
        }

        // Current schedules and the fixed upcoming window do not accept a
        // custom historical date range. Never silently ignore a requested range.
        if (in_array($queryType, ['medication_schedule', 'upcoming_occurrences'], true)
            && ($query['start_date'] !== null || $query['end_date'] !== null)) {
            return $this->safeFailure($id, 'unsupported_input', 'لا يدعم هذا السؤال نطاق تواريخ مخصصاً. أعد صياغته دون تحديد فترة.');
        }

        $startDate = $query['start_date'] ?? $input['start_date'] ?? CarbonImmutable::now($zone)->subDays(6)->toDateString();
        $endDate = $query['end_date'] ?? $input['end_date'] ?? $asOf;
        $startUtc = CarbonImmutable::parse($startDate, $zone)->startOfDay()->utc();
        $endUtc = CarbonImmutable::parse($endDate, $zone)->addDay()->startOfDay()->utc();

        try {
            $this->authorizeQuery($principal, $patientId, $queryType);
            $resultMetadata = null;

            if ($queryType === 'latest_reading') {
                $row = $this->readings->assistantLatest(
                    $query['metric'],
                    $patientId,
                    $query['start_date'] ? $startUtc : null,
                    $query['end_date'] ? $endUtc : null,
                );
                $facts = $this->facts->latest($query['metric'], $row, $id);
            } elseif ($queryType === 'period_readings') {
                $facts = $this->facts->period(
                    $query['metric'],
                    $this->readings->assistantPeriod($query['metric'], $patientId, $startUtc, $endUtc),
                    $id,
                );
            } elseif ($queryType === 'statistics') {
                $analytics = $this->analytics->analyze($principal, $patientId, [
                    'period' => 'custom',
                    'timezone' => $zoneName,
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'include_comparison' => false,
                ]);
                $built = $this->summaryFacts->build($analytics);
                $types = $query['metric'] === 'blood_pressure'
                    ? ['bp_reading_count', 'systolic', 'diastolic', 'pulse']
                    : ['glucose_reading_count', 'blood_glucose'];
                $facts = array_values(array_filter(
                    $built['facts'],
                    fn (array $fact) => in_array($fact['value']['metric'] ?? null, $types, true),
                ));
            } elseif ($queryType === 'medication_schedule') {
                $snapshots = $this->medicationSchedules->activeSchedulesForPatient($principal, $patientId);
                $matches = $this->matchingSchedules($snapshots, $input['message']);
                if ($matches === []) {
                    return $this->safeFailure($id, 'unsupported_input', 'لم أجد جدولاً نشطاً وفعالاً يطابق اسم الدواء المذكور.');
                }
                if (count($matches) > 1) {
                    return $this->safeFailure($id, 'unsupported_input', 'وجدت أكثر من دواء يطابق السؤال. اذكر اسم الدواء المطلوب بوضوح.');
                }
                $built = $this->medicationFacts->schedules($matches, $id);
                $facts = $built['facts'];
                $resultMetadata = $this->metadataFor($built);
            } elseif ($queryType === 'dose_occurrence_history') {
                $built = $this->medicationFacts->occurrences(
                    $this->medicationReads->occurrences($principal, $patientId, $startUtc, $endUtc),
                    $id,
                );
                $facts = $built['facts'];
                $resultMetadata = $this->metadataFor($built);
            } elseif ($queryType === 'upcoming_occurrences') {
                $built = $this->medicationFacts->occurrences(
                    $this->medicationReads->upcomingOccurrences($principal, $patientId),
                    $id,
                );
                $facts = $built['facts'];
                $resultMetadata = $this->metadataFor($built);
            } elseif ($queryType === 'medication_reminder_status') {
                $built = $this->medicationFacts->reminders(
                    $this->medicationReads->reminders($principal, $patientId, $startUtc, $endUtc),
                    $id,
                );
                $facts = $built['facts'];
                $resultMetadata = $this->metadataFor($built);
            } else {
                return $this->safeFailure($id, 'unsupported_input', 'هذا النوع من الأسئلة غير مدعوم حالياً.');
            }

            // Recheck the same authorization domain after retrieval and
            // immediately before any facts leave Laravel for Python.
            $this->authorizeQuery($principal, $patientId, $queryType);
            $response = $this->client->respond([
                'request_id' => $id,
                'request_type' => 'conversation',
                'language' => 'ar',
                'context' => ['period' => 'custom', 'timezone' => $zoneName, 'as_of' => $asOf],
                'intent' => 'direct_query',
                'scope' => $this->scopeFor($queryType, $query['metric']),
                'question' => $input['message'],
                'facts' => $facts,
            ]);

            if ($resultMetadata !== null) {
                $response['result_metadata'] = $resultMetadata;
                if ($resultMetadata['truncated'] && $response['status'] === 'completed'
                    && is_string($response['explanation'])) {
                    $response['explanation'] = rtrim($response['explanation']) . "\n\n"
                        . "تنبيه: شمل هذا الرد {$resultMetadata['returned_count']} سجلاً فقط من أصل "
                        . "{$resultMetadata['total_count']} سجل مطابق بسبب حد عرض النتائج.";
                }
            }

            return $response;
        } catch (AuthorizationException|ValidationException $exception) {
            throw $exception;
        } catch (Throwable) {
            return $this->safeFailure($id, 'unavailable', 'تعذر إعداد الإجابة حالياً. حاول مرة أخرى لاحقاً.');
        }
    }

    /** @param list<object> $snapshots @return list<object> */
    private function matchingSchedules(array $snapshots, string $question): array
    {
        $normalizedQuestion = ' ' . $this->normalizeMedicationName($question) . ' ';
        if (trim($normalizedQuestion) === '') {
            return [];
        }

        return array_values(array_filter($snapshots, function (object $snapshot) use ($normalizedQuestion): bool {
            if (! isset($snapshot->medicationName) || ! is_string($snapshot->medicationName)) {
                return false;
            }
            $name = $this->normalizeMedicationName($snapshot->medicationName);
            if ($name === '') {
                return false;
            }
            if (str_contains($normalizedQuestion, ' ' . $name . ' ')) {
                return true;
            }

            $questionTerms = explode(' ', trim($normalizedQuestion));
            $nameTerms = array_values(array_filter(
                explode(' ', $name),
                static fn (string $term): bool => mb_strlen($term, 'UTF-8') >= 4 && preg_match('/\p{L}/u', $term) === 1,
            ));
            return array_intersect($nameTerms, $questionTerms) !== [];
        }));
    }

    private function normalizeMedicationName(string $value): string
    {
        $value = mb_strtolower($value, 'UTF-8');
        $value = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $value) ?? $value;
        $value = strtr($value, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي']);
        $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? $value;
        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    private function authorizeQuery(Authenticatable $principal, int $patientId, string $queryType): void
    {
        $permission = match ($queryType) {
            'medication_schedule' => PermissionGroup::MedicationsManage,
            'dose_occurrence_history', 'upcoming_occurrences', 'medication_reminder_status' => PermissionGroup::MedicationAdherenceManage,
            default => null,
        };

        if ($permission === null) {
            $this->access->authorize($principal, $patientId);
            return;
        }

        try {
            $allowed = $this->patientAccess->allowsPatientSelfAccess($principal, $patientId)
                || $this->patientAccess->allowsCaregiverPermission($principal, $patientId, $permission);
        } catch (Throwable) {
            $allowed = false;
        }

        if (! $allowed) {
            throw new AuthorizationException('You are not authorized to access this patient medication data.');
        }
    }

    private function scopeFor(string $queryType, ?string $metric): string
    {
        return match ($queryType) {
            'medication_schedule' => 'medication_schedule',
            'dose_occurrence_history', 'upcoming_occurrences' => 'dose_adherence',
            'medication_reminder_status' => 'medication_reminders',
            default => $metric ?? 'overall',
        };
    }

    /** @return array{total_count: int, returned_count: int, truncated: bool} */
    private function metadataFor(array $built): array
    {
        $total = (int) $built['total_count'];
        $returned = count($built['facts']);
        return ['total_count' => $total, 'returned_count' => $returned, 'truncated' => $total > $returned];
    }

    private function safeFailure(string $id, string $category, string $message): array
    {
        return [
            'request_id' => $id,
            'status' => 'error',
            'language' => 'ar',
            'facts' => [],
            'explanation' => null,
            'referenced_fact_ids' => [],
            'error_category' => $category,
            'message' => $message,
        ];
    }
}
