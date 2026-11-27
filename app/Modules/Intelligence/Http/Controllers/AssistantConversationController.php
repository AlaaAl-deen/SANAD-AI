<?php

namespace App\Modules\Intelligence\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Intelligence\Application\AssistantConversationApplicationService;
use App\Modules\Intelligence\Http\Requests\AssistantConversationRequest;
use Illuminate\Http\JsonResponse;

final class AssistantConversationController extends Controller
{
    public function __invoke(
        AssistantConversationRequest $request,
        int $patientProfile,
        AssistantConversationApplicationService $assistant,
    ): JsonResponse {
        return response()->json($assistant->receive($request->user(), $patientProfile, $request->validated()));
    }
}
