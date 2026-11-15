<?php

namespace App\Modules\Notifications\Services;

use App\Modules\Notifications\Contracts\AuthenticationEmailDispatcher;
use App\Modules\Notifications\Data\AuthenticationEmailMessage;
use App\Modules\Notifications\Jobs\SendAuthenticationEmail;
use Illuminate\Support\Facades\Log;

/**
 * Validates the approved message and queues one encrypted job.
 *
 * A dispatch failure is not swallowed: Identity must see it and preserve the
 * pending registration (C-08, D-12). Notifications makes no eligibility or
 * account-existence decision.
 */
class QueuedAuthenticationEmailDispatcher implements AuthenticationEmailDispatcher
{
    public function send(AuthenticationEmailMessage $message): void
    {
        if ($this->expired($message)) {
            $this->logExpired($message);

            return;
        }

        SendAuthenticationEmail::dispatch($message);
    }

    private function expired(AuthenticationEmailMessage $message): bool
    {
        return now('UTC')->getTimestamp() >= $message->expiresAt->getTimestamp();
    }

    private function logExpired(AuthenticationEmailMessage $message): void
    {
        Log::channel(config('audit.operations_channel', 'operations'))->error('notification.email.expired', [
            'correlation_id' => $message->correlationId,
            'template' => $message->template(),
            'delivery_attempt' => 0,
        ]);
    }
}
