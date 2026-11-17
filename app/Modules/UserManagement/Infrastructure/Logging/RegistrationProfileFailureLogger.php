<?php

namespace App\Modules\UserManagement\Infrastructure\Logging;

use App\Support\Observability\CorrelationContext;
use Closure;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

class RegistrationProfileFailureLogger
{
    private const SAFE_CONTEXT_KEYS = [
        'user_id',
        'event_name',
        'source',
        'occurred_at',
        'correlation_id',
        'exception_class',
        'failure_category',
        'driver_error_code',
    ];

    private readonly Closure $fallbackWriter;

    public function __construct(?Closure $fallbackWriter = null)
    {
        $this->fallbackWriter = $fallbackWriter ?? static function (string $line): void {
            @error_log($line);
        };
    }

    public function error(
        string $eventName,
        string $source,
        ?int $userId,
        ?DateTimeImmutable $occurredAt,
        Throwable $exception,
        string $failureCategory,
    ): void {
        $context = $this->context($eventName, $source, $userId, $occurredAt, $failureCategory);
        $context['exception_class'] = $exception::class;

        if (isset($exception->errorInfo[1]) && is_numeric($exception->errorInfo[1])) {
            $context['driver_error_code'] = (int) $exception->errorInfo[1];
        }

        $this->write('error', $eventName, $context);
    }

    public function warning(
        string $eventName,
        string $source,
        ?int $userId,
        ?DateTimeImmutable $occurredAt,
        string $failureCategory,
    ): void {
        $this->write('warning', $eventName, $this->context($eventName, $source, $userId, $occurredAt, $failureCategory));
    }

    private function context(
        string $eventName,
        string $source,
        ?int $userId,
        ?DateTimeImmutable $occurredAt,
        string $failureCategory,
    ): array {
        $context = [
            'event_name' => $eventName,
            'source' => $source,
            'failure_category' => $failureCategory,
        ];

        if ($userId !== null) {
            $context['user_id'] = $userId;
        }

        if ($occurredAt !== null) {
            $context['occurred_at'] = $occurredAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        }

        try {
            $correlationId = app(CorrelationContext::class)->current();

            if ($correlationId !== null) {
                $context['correlation_id'] = $correlationId;
            }
        } catch (Throwable) {
            // Correlation metadata is optional and must not interrupt failure handling.
        }

        return array_intersect_key($context, array_flip(self::SAFE_CONTEXT_KEYS));
    }

    private function write(string $level, string $eventName, array $context): void
    {
        $safeContext = array_intersect_key($context, array_flip(self::SAFE_CONTEXT_KEYS));

        try {
            Log::channel(config('audit.operations_channel', 'operations'))
                ->log($level, $eventName, $safeContext);

            return;
        } catch (Throwable) {
            // The PHP error log is the last resort; never forward exception messages or traces.
        }

        try {
            $line = json_encode([
                'level' => strtoupper($level),
                'event' => $eventName,
                'context' => $safeContext,
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);

            if (is_string($line)) {
                ($this->fallbackWriter)($line);
            }
        } catch (Throwable) {
            // Failure of both logging paths must not escape the subscription boundary.
        }
    }
}
