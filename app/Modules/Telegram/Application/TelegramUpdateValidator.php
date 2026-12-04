<?php

namespace App\Modules\Telegram\Application;

use Illuminate\Validation\ValidationException;

final class TelegramUpdateValidator
{
    /** @return array{update_id: int, type: string, chat_id: int, telegram_id: int, text?: string, callback_id?: string, callback_data?: string} */
    public function validate(array $update): array
    {
        $errors = [];
        if (array_diff(array_keys($update), ['update_id', 'message', 'callback_query']) !== []) {
            $errors['update'] = 'The Telegram update contains unsupported fields.';
        }
        if (! isset($update['update_id']) || filter_var($update['update_id'], FILTER_VALIDATE_INT) === false || (int) $update['update_id'] < 0) {
            $errors['update_id'] = 'A valid update identifier is required.';
        }

        $message = $update['message'] ?? null;
        $callback = $update['callback_query'] ?? null;
        if (count(array_intersect(['message', 'callback_query'], array_keys($update))) !== 1
            || (isset($update['message']) && isset($update['callback_query']))) {
            $errors['update'] = 'Exactly one supported update type is required.';
        } elseif (is_array($message)) {
            $chat = $message['chat'] ?? null;
            if (! is_array($chat) || ($chat['type'] ?? null) !== 'private' || filter_var($chat['id'] ?? null, FILTER_VALIDATE_INT) === false) {
                $errors['chat'] = 'Only private Telegram chats are supported.';
            }
            $from = $message['from'] ?? null;
            if (! is_array($from) || filter_var($from['id'] ?? null, FILTER_VALIDATE_INT) === false) {
                $errors['from'] = 'A valid Telegram sender is required.';
            }
            if (! is_string($message['text'] ?? null) || mb_strlen($message['text'], 'UTF-8') > 4096) {
                $errors['text'] = 'A supported text message is required.';
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            return ['update_id' => (int) $update['update_id'], 'type' => 'message', 'chat_id' => (int) $chat['id'], 'telegram_id' => (int) $from['id'], 'text' => $message['text']];
        } elseif (is_array($callback)) {
            $message = $callback['message'] ?? null;
            $chat = is_array($message) ? ($message['chat'] ?? null) : null;
            if (! is_array($chat) || ($chat['type'] ?? null) !== 'private' || filter_var($chat['id'] ?? null, FILTER_VALIDATE_INT) === false) {
                $errors['chat'] = 'Only private Telegram chats are supported.';
            }
            $from = $callback['from'] ?? null;
            if (! is_array($from) || filter_var($from['id'] ?? null, FILTER_VALIDATE_INT) === false) {
                $errors['from'] = 'A valid Telegram sender is required.';
            }
            if (! is_string($callback['id'] ?? null) || $callback['id'] === '' || mb_strlen($callback['id'], 'UTF-8') > 256) {
                $errors['callback_query.id'] = 'A valid callback identifier is required.';
            }
            if (! is_string($callback['data'] ?? null) || mb_strlen($callback['data'], 'UTF-8') > 64) {
                $errors['callback_query.data'] = 'A supported callback is required.';
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            return ['update_id' => (int) $update['update_id'], 'type' => 'callback', 'chat_id' => (int) $chat['id'], 'telegram_id' => (int) $from['id'], 'callback_id' => $callback['id'], 'callback_data' => $callback['data']];
        }

        throw ValidationException::withMessages($errors + ['update' => 'The Telegram update is malformed or unsupported.']);
    }
}
