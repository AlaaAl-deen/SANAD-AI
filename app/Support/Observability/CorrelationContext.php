<?php

namespace App\Support\Observability;

use Illuminate\Support\Str;

/**
 * Holds the correlation ID for the current execution context.
 *
 * The context is internal. HTTP clients cannot supply or override it.
 */
class CorrelationContext
{
    private ?string $correlationId = null;

    /**
     * Return the current ID, generating a UUIDv7 lazily when none is set.
     */
    public function id(): string
    {
        return $this->correlationId ??= (string) Str::uuid7();
    }

    /**
     * Return the current ID without generating a new one.
     */
    public function current(): ?string
    {
        return $this->correlationId;
    }

    /**
     * Explicitly set the current ID.
     */
    public function set(string $correlationId): void
    {
        $this->correlationId = $correlationId;
    }

    /**
     * Run a callback with the supplied ID and restore the previous context.
     */
    public function run(string $correlationId, callable $callback): mixed
    {
        $previous = $this->correlationId;
        $this->correlationId = $correlationId;

        try {
            return $callback();
        } finally {
            $this->correlationId = $previous;
        }
    }

    /**
     * Clear the current ID.
     */
    public function forget(): void
    {
        $this->correlationId = null;
    }
}
