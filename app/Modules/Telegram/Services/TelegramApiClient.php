<?php

namespace App\Modules\Telegram\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

final class TelegramApiClient
{
    public function sendMessage(int $chatId, string $text, ?array $replyMarkup = null): bool
    {
        $payload = ['chat_id' => $chatId, 'text' => $text];
        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }

        return $this->post('sendMessage', $payload);
    }

    public function sendMessageChunked(int $chatId, string $text, ?array $replyMarkup = null): bool
    {
        $chunks = [];
        $remaining = $text;
        $limit = 4000;

        while (mb_strlen($remaining, 'UTF-8') > $limit) {
            $candidate = mb_substr($remaining, 0, $limit, 'UTF-8');
            $breakAt = mb_strrpos($candidate, "\n", 0, 'UTF-8');
            if ($breakAt === false || $breakAt < (int) ($limit * 0.6)) {
                $breakAt = mb_strrpos($candidate, ' ', 0, 'UTF-8');
            }
            $take = $breakAt !== false && $breakAt > 0 ? $breakAt + 1 : $limit;
            $chunks[] = mb_substr($remaining, 0, $take, 'UTF-8');
            $remaining = mb_substr($remaining, $take, null, 'UTF-8');
        }
        $chunks[] = $remaining;

        foreach ($chunks as $index => $chunk) {
            $markup = $index === count($chunks) - 1 ? $replyMarkup : null;
            if (! $this->sendMessage($chatId, $chunk, $markup)) {
                return false;
            }
        }

        return true;
    }

    public function answerCallbackQuery(string $callbackId): bool
    {
        return $this->post('answerCallbackQuery', ['callback_query_id' => $callbackId]);
    }

    private function post(string $method, array $payload): bool
    {
        $token = config('services.telegram.bot_token');
        if (! is_string($token) || $token === '') {
            return false;
        }

        try {
            $response = Http::baseUrl('https://api.telegram.org/bot'.$token)
                ->connectTimeout((float) config('services.telegram.connect_timeout', 2))
                ->timeout((float) config('services.telegram.request_timeout', 8))
                ->acceptJson()->asJson()->post('/'.$method, $payload);

            return $response->successful() && $response->json('ok') === true;
        } catch (Throwable) {
            // Transport exceptions can contain the tokenized URL; do not log or rethrow them.
            return false;
        }
    }
}
