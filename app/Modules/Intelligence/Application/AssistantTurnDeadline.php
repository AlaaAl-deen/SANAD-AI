<?php

namespace App\Modules\Intelligence\Application;

use App\Modules\Intelligence\Exceptions\AssistantTurnDeadlineExceededException;

/** Monotonic wall-clock budget shared by every stage of one assistant turn. */
final class AssistantTurnDeadline
{
    private function __construct(private readonly int $deadlineNanoseconds) {}

    public static function start(float $seconds = 30.0): self
    {
        if (! is_finite($seconds) || $seconds <= 0) {
            throw new AssistantTurnDeadlineExceededException;
        }
        return new self(hrtime(true) + (int) ($seconds * 1_000_000_000));
    }

    public function remainingSeconds(): float
    {
        $remaining = ($this->deadlineNanoseconds - hrtime(true)) / 1_000_000_000;
        if ($remaining <= 0) {
            throw new AssistantTurnDeadlineExceededException;
        }
        return $remaining;
    }

    public function boundedTimeout(float $configuredSeconds): float
    {
        if (! is_finite($configuredSeconds) || $configuredSeconds <= 0) {
            throw new AssistantTurnDeadlineExceededException;
        }
        return min($configuredSeconds, $this->remainingSeconds());
    }
}
