<?php

namespace App\Modules\Notifications\Jobs;

use App\Modules\Notifications\Data\AuthenticationEmailMessage;
use App\Modules\Notifications\Data\AuthenticationEmailType;
use App\Modules\Notifications\Exceptions\AuthenticationEmailDeliveryException;
use App\Modules\Notifications\Mail\PasswordResetEmail;
use App\Modules\Notifications\Mail\VerificationEmail;
use App\Support\Observability\CorrelationContext;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendAuthenticationEmail implements ShouldBeEncrypted, ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 4;

    public array $backoff = [30, 120, 300];

    public int $timeout = 30;

    public function __construct(public readonly AuthenticationEmailMessage $message) {}

    public function handle(CorrelationContext $context): void
    {
        $context->run($this->message->correlationId, function (): void {
            if ($this->expired()) {
                $this->log('notification.email.expired');

                return;
            }

            try {
                Mail::to($this->message->recipient)->sendNow($this->mailable());
            } catch (Throwable $exception) {
                $this->log('notification.email.failed_attempt', $exception);

                // The original throwable is discarded on purpose. Its message
                // can contain the recipient, server response, or request data,
                // and the framework persists the final exception text.
                throw new AuthenticationEmailDeliveryException;
            }
        });
    }

    public function failed(?Throwable $exception = null): void
    {
        $this->log('notification.email.failed', $exception);
    }

    private function expired(): bool
    {
        return now('UTC')->getTimestamp() >= $this->message->expiresAt->getTimestamp();
    }

    private function mailable(): VerificationEmail|PasswordResetEmail
    {
        return match ($this->message->type) {
            AuthenticationEmailType::Verification => new VerificationEmail(
                $this->message->actionUrl,
                $this->message->expiresAt,
            ),
            AuthenticationEmailType::PasswordReset => new PasswordResetEmail(
                $this->message->actionUrl,
                $this->message->expiresAt,
            ),
        };
    }

    private function log(string $event, ?Throwable $exception = null): void
    {
        $context = [
            'correlation_id' => $this->message->correlationId,
            'template' => $this->message->template(),
            'delivery_attempt' => $this->attempts(),
            'queue' => $this->queue ?? config('queue.default'),
        ];

        if ($exception !== null) {
            $code = $exception->getCode();
            $context['exception_class'] = $exception::class;
            $context['error_code'] = $code === 0 || $code === '' ? null : $code;
        }

        Log::channel(config('audit.operations_channel', 'operations'))->error($event, $context);
    }
}
