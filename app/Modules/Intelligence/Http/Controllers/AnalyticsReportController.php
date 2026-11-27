<?php

namespace App\Modules\Intelligence\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Intelligence\Application\AnalyticsApplicationService;
use App\Modules\Intelligence\Application\AssistantApplicationService;
use App\Modules\Intelligence\Exceptions\AnalyticsConfigurationException;
use App\Modules\Intelligence\Exceptions\AnalyticsProcessingTimeoutException;
use App\Modules\Intelligence\Exceptions\AnalyticsResourceLimitException;
use App\Modules\Intelligence\Exceptions\AnalyticsServiceException;
use App\Modules\Intelligence\Exceptions\InvalidAnalyticsSelectionException;
use App\Modules\Intelligence\Http\Requests\AnalyticsRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

final class AnalyticsReportController extends Controller
{
    public function __invoke(
        AnalyticsRequest $request,
        int $patientProfile,
        AnalyticsApplicationService $analytics,
        AssistantApplicationService $assistant,
    ): JsonResponse {
        $principal = $request->user();
        if ($principal === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        try {
            $analyticsResult = $analytics->analyze($principal, $patientProfile, $request->validated());
        } catch (AuthorizationException) {
            return response()->json(['message' => 'You are not authorized to access this patient data.'], 403);
        } catch (InvalidAnalyticsSelectionException) {
            throw ValidationException::withMessages([
                'period' => 'The selected analytics period is invalid or unsupported.',
            ]);
        } catch (AnalyticsConfigurationException) {
            return response()->json(['message' => 'Unable to process the analytics request.'], 500);
        } catch (AnalyticsResourceLimitException) {
            return response()->json(['message' => 'The analytics request exceeds supported limits.'], 413);
        } catch (AnalyticsProcessingTimeoutException) {
            return response()->json(['message' => 'Analytics service request failed.'], 504);
        } catch (AnalyticsServiceException) {
            return response()->json(['message' => 'Analytics service request failed.'], 502);
        } catch (Throwable) {
            return response()->json(['message' => 'Unable to process the analytics request.'], 500);
        }

        $replacedWithUnavailable = false;
        try {
            $assistantSummary = $assistant->summarize($analyticsResult);
        } catch (InvalidArgumentException) {
            $assistantSummary = $this->assistantError($analyticsResult['request_id'], 'invalid_output');
        } catch (Throwable) {
            // Assistant failure must not discard an already successful deterministic analysis.
            $assistantSummary = $this->assistantError($analyticsResult['request_id'], 'unavailable');
            $replacedWithUnavailable = true;
        }

        $this->logAssistantSummaryDiagnostics($analyticsResult, $assistantSummary, $replacedWithUnavailable);

        return response()->json([
            'analytics' => $analyticsResult,
            'assistant_summary' => $assistantSummary,
        ])->header('Cache-Control', 'private, no-store');
    }

    /** @return array<string, mixed> */
    private function assistantError(string $requestId, string $category): array
    {
        return [
            'request_id' => $requestId,
            'status' => 'error',
            'language' => 'ar',
            'facts' => [],
            'explanation' => null,
            'referenced_fact_ids' => [],
            'error_category' => $category,
        ];
    }

    /** Log only fixed summary metadata; never log facts, explanations, or request IDs. */
    private function logAssistantSummaryDiagnostics(
        array $analytics,
        array $summary,
        bool $replacedWithUnavailable,
    ): void {
        try {
            $requestId = $analytics['request_id'] ?? null;
            $validRequestId = is_string($requestId)
                && preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[1-8][0-9a-fA-F]{3}-[89aAbB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}$/D', $requestId) === 1;
            $summaryRequestId = $summary['request_id'] ?? null;
            $errorCategory = $summary['error_category'] ?? null;
            $allowedErrorCategories = [
                'disabled', 'unavailable', 'timeout', 'invalid_output', 'insufficient_data', 'unsupported_input',
            ];

            Log::info('intelligence.smart_summary.response_diagnostic', [
                'event' => 'intelligence.smart_summary.response_diagnostic',
                'correlation_id' => $validRequestId ? substr(hash('sha256', $requestId), 0, 16) : null,
                'assistant_status' => in_array($summary['status'] ?? null, ['completed', 'error'], true)
                    ? $summary['status']
                    : 'unknown',
                'assistant_error_category' => $errorCategory === null
                    ? null
                    : (in_array($errorCategory, $allowedErrorCategories, true) ? $errorCategory : 'unknown'),
                'request_id_matches' => $validRequestId && is_string($summaryRequestId)
                    && hash_equals($requestId, $summaryRequestId),
                'explanation_nonblank' => is_string($summary['explanation'] ?? null)
                    && trim($summary['explanation']) !== '',
                'facts_valid_bounded_array' => is_array($summary['facts'] ?? null)
                    && array_is_list($summary['facts']) && count($summary['facts']) <= 10,
                'referenced_fact_ids_valid_bounded_array' => is_array($summary['referenced_fact_ids'] ?? null)
                    && array_is_list($summary['referenced_fact_ids'])
                    && count($summary['referenced_fact_ids']) <= 10
                    && $this->validFactIdList($summary['referenced_fact_ids']),
                'error_category_is_null' => $errorCategory === null,
                'replaced_with_safe_unavailable_result' => $replacedWithUnavailable,
            ]);
        } catch (Throwable) {
            // Diagnostics must not change the composite response behavior.
        }
    }

    /** @param array<mixed> $factIds */
    private function validFactIdList(array $factIds): bool
    {
        foreach ($factIds as $factId) {
            if (! is_string($factId) || preg_match('/^f_[0-9a-f]{8}$/D', $factId) !== 1) {
                return false;
            }
        }

        return true;
    }
}
