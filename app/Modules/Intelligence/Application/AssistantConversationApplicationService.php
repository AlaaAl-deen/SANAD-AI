<?php

namespace App\Modules\Intelligence\Application;

use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\HealthData\Application\HealthReadingManager;
use App\Modules\Intelligence\Services\AssistantServiceClient;
use App\Modules\Intelligence\Exceptions\AssistantTurnDeadlineExceededException;
use App\Modules\Intelligence\Exceptions\AnalyticsConfigurationException;
use App\Modules\Intelligence\Exceptions\AnalyticsProcessingTimeoutException;
use App\Modules\Intelligence\Exceptions\AnalyticsResourceLimitException;
use App\Modules\Intelligence\Exceptions\AnalyticsServiceException;
use App\Modules\MedicationAdherence\Application\AssistantMedicationReadService;
use App\Modules\MedicationManagement\Contracts\MedicationScheduleReadContract;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/** Orchestrates one request-scoped assistant conversation over authorized facts. */
final class AssistantConversationApplicationService implements AssistantConversationReceiver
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
        private readonly AnalyticsOperationPlanValidator $operationPlans,
        private readonly AnalyticsV2ConversationService $analyticsV2,
        private readonly AssistantConversationContext $conversationContext,
    ) {}

    /**
     * @param  array{message: string, start_date?: string, end_date?: string, timezone?: string, context_token?: string}  $input
     * @return array<string, mixed>
     */
    public function receive(Authenticatable $principal, int $patientId, array $input): array
    {
        $id = (string) Str::uuid();
        $deadline = AssistantTurnDeadline::start(30.0);
        $zoneName = $input['timezone'] ?? config('services.intelligence.assistant_timezone', 'Asia/Aden');
        $zone = new DateTimeZone($zoneName);
        $turnAsOf = CarbonImmutable::now('UTC');
        $asOf = $turnAsOf->setTimezone($zone)->toDateString();
        $isWeeklyFollowUp = AssistantConversationContext::isGlucoseWeeklyFollowUp($input['message']);
        $followUpReference = $isWeeklyFollowUp
            ? $this->conversationContext->resolve($input['context_token'] ?? null, $principal, $patientId)
            : null;
        if ($isWeeklyFollowUp && $followUpReference === null) {
            return $this->safeFailure($id, 'unsupported_input', 'ما المؤشر الصحي الذي تريد مقارنته بالأسبوع الماضي؟ اسأل أولاً عن تحليل محدد ثم أعد طلب المقارنة.');
        }
        $context = ['timezone' => $zoneName, 'as_of' => $asOf];
        if ($followUpReference !== null) $context['follow_up_reference'] = $followUpReference;
        if (isset($input['start_date'])) {
            $context += ['period' => 'custom', 'start_date' => $input['start_date'], 'end_date' => $input['end_date']];
        }

        try {
            $plan = $this->client->planTurn(['request_id' => $id, 'question' => $input['message'], 'context' => $context], $deadline);
        } catch (AssistantTurnDeadlineExceededException) {
            return $this->safeFailure($id, 'timeout', 'استغرق إعداد الإجابة وقتاً أطول من المسموح. حاول مرة أخرى.');
        } catch (Throwable $exception) {
            $this->logPipelineFailure('planning', $id, $exception);
            return $this->safeFailure($id, 'unavailable', 'تعذر الوصول إلى المساعد حالياً. حاول مرة أخرى لاحقاً.');
        }

        if (($plan['status'] ?? null) === 'ambiguous') {
            $clarification = ($plan['clarification_target'] ?? null) === 'period'
                ? 'ما الفترة الزمنية التي تريد مراجعتها؟'
                : 'ما الجانب الصحي الذي تريد تقييمه تحديدًا؟ يمكنك ذكر المؤشر أو القراءة المقصودة.';
            return $this->safeFailure(
                $id,
                'unsupported_input',
                $clarification,
            );
        }
        if (($plan['status'] ?? null) !== 'planned') {
            return $this->safeFailure(
                $id,
                'unsupported_input',
                'لم أتمكن من تحديد نوع سؤال مدعوم بوضوح. أعد صياغة السؤال حول القراءات أو التحليلات أو الأدوية والجرعات والتذكيرات.',
            );
        }

        if (($plan['plan_type'] ?? null) === 'conversational') {
            return [
                'request_id' => $id,
                'status' => 'completed',
                'language' => 'ar',
                'facts' => [],
                'explanation' => $plan['conversational_response'],
                'referenced_fact_ids' => [],
                'error_category' => null,
            ];
        }

        // Education is a fact-free path. It must exit before analytics plan
        // validation, patient authorization for reading access, or retrieval.
        if (($plan['plan_type'] ?? null) === 'education') {
            try {
                $response = $this->client->respond([
                    'request_id' => $id,
                    'request_type' => 'education',
                    'language' => 'ar',
                    'question' => $plan['normalized_question'] ?? $input['message'],
                    'facts' => [],
                ], $deadline);
                return $response;
            } catch (AssistantTurnDeadlineExceededException) {
                return $this->safeFailure($id, 'timeout', 'استغرق إعداد الإجابة وقتاً أطول من المسموح. حاول مرة أخرى.');
            } catch (Throwable) {
                return $this->safeFailure($id, 'unavailable', 'تعذر إعداد الإجابة التعليمية حالياً. حاول مرة أخرى لاحقاً.');
            }
        }

        try {
            $validated = $this->operationPlans->validate($plan, $input, $zoneName, $asOf);
        } catch (Throwable) {
            return $this->safeFailure($id, 'unsupported_input', 'تعذر تحديد التحليل المطلوب بأمان.');
        }
        if ($validated['variant'] === 'analytics_operations') {
            try {
                $deadline->remainingSeconds();
                $built = $this->analyticsV2->execute($principal, $patientId, $validated, ['request_id'=>$id], $zoneName, $turnAsOf, $deadline);
                $scope = count(array_unique(array_column($validated['operations'], 'metric'))) === 1
                    ? $validated['operations'][0]['metric'] : 'overall';
                $response = $this->client->respond([
                    'request_id'=>$id,'request_type'=>'conversation','language'=>'ar',
                    'context'=>array_filter(['period'=>'custom','timezone'=>$zoneName,'as_of'=>$asOf,
                        'follow_up_reference'=>$followUpReference]),
                    'intent'=>'direct_query','scope'=>$scope,'question'=>$input['message'],'facts'=>$built['facts'],
                ], $deadline);
                $response['result_metadata']=['analytics_status'=>$built['analytics_status'],'operations'=>$built['operations']];
                if ($this->canEstablishGlucoseAverageContext($validated, $built, $response)) {
                    $response['conversation_context'] = $this->conversationContext->issue($principal, $patientId);
                }
                return $response;
            } catch (AuthorizationException|ValidationException $exception) { throw $exception; }
            catch (AssistantTurnDeadlineExceededException) { return $this->safeFailure($id,'timeout','استغرق إعداد الإجابة وقتاً أطول من المسموح. حاول مرة أخرى.'); }
            catch (AnalyticsProcessingTimeoutException) { return $this->safeFailure($id,'timeout','استغرق إعداد الإجابة وقتاً أطول من المسموح. حاول مرة أخرى.'); }
            catch (Throwable $exception) {
                $this->logPipelineFailure('analytics_operations_or_response', $id, $exception);
                return $this->safeFailure($id,'unavailable','تعذر إعداد الإجابة حالياً. حاول مرة أخرى لاحقاً.');
            }
        }
        $query = $validated;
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

        $startDate = $query['start_date'] ?? $input['start_date'] ?? $turnAsOf->setTimezone($zone)->subDays(6)->toDateString();
        $endDate = $query['end_date'] ?? $input['end_date'] ?? $asOf;
        $startUtc = CarbonImmutable::parse($startDate, $zone)->startOfDay()->utc();
        $endUtc = CarbonImmutable::parse($endDate, $zone)->addDay()->startOfDay()->utc();
        if ($endDate === $asOf && $turnAsOf < $endUtc) {
            $endUtc = $turnAsOf;
        }

        try {
            $deadline->remainingSeconds();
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
                ], $deadline, $turnAsOf);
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
            $deadline->remainingSeconds();
            $this->authorizeQuery($principal, $patientId, $queryType);
            $responseContext = ['period' => 'custom', 'timezone' => $zoneName, 'as_of' => $asOf];
            if ($queryType === 'statistics') {
                $responseContext['start_date'] = $startDate;
                $responseContext['end_date'] = $endDate;
            }
            $response = $this->client->respond([
                'request_id' => $id,
                'request_type' => 'conversation',
                'language' => 'ar',
                'context' => $responseContext,
                'intent' => 'direct_query',
                'scope' => $this->scopeFor($queryType, $query['metric']),
                'question' => $input['message'],
                'facts' => $facts,
            ], $deadline);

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
        } catch (AssistantTurnDeadlineExceededException) {
            return $this->safeFailure($id, 'timeout', 'استغرق إعداد الإجابة وقتاً أطول من المسموح. حاول مرة أخرى.');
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

    private function logPipelineFailure(string $stage, string $correlationId, Throwable $exception): void
    {
        $category = match (true) {
            $exception instanceof AssistantTurnDeadlineExceededException,
            $exception instanceof AnalyticsProcessingTimeoutException => 'timeout',
            $exception instanceof AnalyticsConfigurationException => 'configuration',
            $exception instanceof AnalyticsResourceLimitException => 'resource_limit',
            $exception instanceof AnalyticsServiceException => 'analytics_service',
            $exception instanceof ValidationException => 'validation',
            $exception instanceof RuntimeException => 'runtime',
            default => 'unexpected',
        };

        try {
            Log::warning('intelligence.assistant.pipeline_failure', [
                'stage' => $stage,
                'category' => $category,
                'exception_class' => get_class($exception),
                'correlation_id' => $correlationId,
            ]);
        } catch (Throwable) {
            // Diagnostic logging must not change the safe response behavior.
        }
    }

    private function canEstablishGlucoseAverageContext(array $plan, array $built, array $response): bool
    {
        $operations = $plan['operations'] ?? [];
        $metadata = $built['operations'] ?? [];
        $facts = $built['facts'] ?? [];
        $analyticsStatus = $built['analytics_status'] ?? null;
        if (($response['status'] ?? null) !== 'completed'
            || ! in_array($analyticsStatus, ['completed', 'partial'], true)
            || ! is_array($operations) || ! is_array($metadata) || ! is_array($facts)
            || count($operations) !== 1 || count($metadata) !== 1 || count($facts) !== 1) return false;
        if (! is_array($operations[0] ?? null) || ! is_array($metadata[0] ?? null) || ! is_array($facts[0] ?? null)) return false;

        $operation = $operations[0];
        $result = $metadata[0];
        $fact = $facts[0];
        $value = $fact['value'] ?? null;
        if (($operation['operation_id'] ?? null) !== 'glucose_average_last_7_days'
            || ($operation['operation'] ?? null) !== 'aggregate'
            || ($operation['metric'] ?? null) !== 'blood_glucose'
            || ($result['operation_id'] ?? null) !== 'glucose_average_last_7_days'
            || ($result['status'] ?? null) !== $analyticsStatus
            || ! in_array($result['status'] ?? null, ['completed', 'partial'], true)
            || ($fact['fact_type'] ?? null) !== 'analytics_operation'
            || ! is_array($value)
            || ($value['kind'] ?? null) !== 'analytics_operation'
            || ($value['operation_id'] ?? null) !== 'glucose_average_last_7_days'
            || ($value['operation'] ?? null) !== 'aggregate'
            || ($value['metric'] ?? null) !== 'blood_glucose'
            || ($value['status'] ?? null) !== $result['status']
            || ($value['error_code'] ?? null) !== null) return false;

        $periodId = $operation['period_id'] ?? null;
        $periods = $plan['periods'] ?? [];
        $factPeriods = $value['periods'] ?? null;
        $data = $value['data'] ?? null;
        if (! is_string($periodId) || ! is_array($periods) || count($periods) !== 1
            || ! is_array($factPeriods) || count($factPeriods) !== 1
            || ! is_array($periods[0] ?? null) || ($periods[0]['period_id'] ?? null) !== $periodId
            || ! is_array($factPeriods[0] ?? null)
            || ($factPeriods[0]['period_id'] ?? null) !== $periodId
            || ($factPeriods[0]['start_date'] ?? null) !== ($periods[0]['start_date'] ?? null)
            || ($factPeriods[0]['end_date'] ?? null) !== ($periods[0]['end_date'] ?? null)
            || ! is_array($data) || ($data['kind'] ?? null) !== 'aggregate'
            || ($data['metric'] ?? null) !== 'blood_glucose' || ($data['period_id'] ?? null) !== $periodId
            || ($data['unit'] ?? null) !== 'mmol/L' || ($data['blood_pressure'] ?? null) !== null) return false;

        $readingCount = $data['reading_count'] ?? null;
        $glucose = $data['glucose'] ?? null;
        if (! is_int($readingCount) || $readingCount < 1 || $readingCount > 40_000 || ! is_array($glucose)
            || ($glucose['reading_count'] ?? null) !== $readingCount) return false;
        $mean = $glucose['mean'] ?? null;
        $minimum = $glucose['minimum'] ?? null;
        $maximum = $glucose['maximum'] ?? null;
        if (! is_string($mean) || ! is_string($minimum) || ! is_string($maximum)
            || preg_match('/^[0-9]+\.[0-9]{2}$/D', $mean) !== 1
            || preg_match('/^[0-9]+\.[0-9]{2}$/D', $minimum) !== 1
            || preg_match('/^[0-9]+\.[0-9]{2}$/D', $maximum) !== 1) return false;
        return (float) $minimum <= (float) $mean && (float) $mean <= (float) $maximum;
    }
}
