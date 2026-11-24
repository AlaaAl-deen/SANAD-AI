<?php

namespace App\Modules\Intelligence\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Intelligence\Application\AnalyticsApplicationService;
use App\Modules\Intelligence\Exceptions\AnalyticsConfigurationException;
use App\Modules\Intelligence\Exceptions\AnalyticsProcessingTimeoutException;
use App\Modules\Intelligence\Exceptions\AnalyticsResourceLimitException;
use App\Modules\Intelligence\Exceptions\AnalyticsServiceException;
use App\Modules\Intelligence\Exceptions\InvalidAnalyticsSelectionException;
use App\Modules\Intelligence\Http\Requests\AnalyticsRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Throwable;

final class AnalyticsController extends Controller
{
    public function __invoke(
        AnalyticsRequest $request,
        int $patientProfile,
        AnalyticsApplicationService $analytics,
    ): JsonResponse {
        $principal = $request->user();
        if ($principal === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        try {
            return response()->json($analytics->analyze($principal, $patientProfile, $request->validated()));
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
    }
}
