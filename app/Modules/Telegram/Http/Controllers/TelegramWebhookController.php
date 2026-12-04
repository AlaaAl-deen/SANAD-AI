<?php

namespace App\Modules\Telegram\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Telegram\Application\TelegramUpdateValidator;
use App\Modules\Telegram\Application\TelegramWebhookApplicationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TelegramWebhookController extends Controller
{
    private const MAX_BODY_BYTES = 65_536;

    public function __invoke(
        Request $request,
        TelegramUpdateValidator $validator,
        TelegramWebhookApplicationService $webhook,
    ): JsonResponse {
        $configuredSecret = config('services.telegram.webhook_secret');
        $providedSecret = $request->header('X-Telegram-Bot-Api-Secret-Token');
        if (! is_string($configuredSecret) || $configuredSecret === ''
            || ! is_string($providedSecret) || $providedSecret === ''
            || ! hash_equals($configuredSecret, $providedSecret)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $contentLength = $request->header('Content-Length');
        if (($contentLength !== null && ctype_digit($contentLength) && (int) $contentLength > self::MAX_BODY_BYTES)
            || strlen($request->getContent()) > self::MAX_BODY_BYTES) {
            return response()->json(['message' => 'Payload too large.'], 413);
        }

        $update = $validator->validate($request->json()->all());
        $result = $webhook->handle($update);
        if (in_array($result, ['busy', 'failed', 'stale'], true)) {
            return response()->json(['ok' => false], 503);
        }

        return response()->json(['ok' => true]);
    }
}
