<?php

namespace App\Modules\Audit\Services;

use App\Modules\Audit\Contracts\AttemptedIdentityHasher;
use RuntimeException;

/**
 * HMAC-SHA-256 pseudonymisation of attempted login identities.
 *
 * The submitted bytes are hashed exactly as received. Audit adds no
 * lowercase, whitespace, trimming, or Unicode normalization (C-02, D-15).
 */
class HmacAttemptedIdentityHasher implements AttemptedIdentityHasher
{
    private const MINIMUM_KEY_LENGTH = 32;

    /** Fail during application boot, before web traffic can reach Identity. */
    public static function assertConfigured(): void
    {
        $key = config('audit.identity_hmac_key');

        if (! is_string($key) || strlen($key) < self::MINIMUM_KEY_LENGTH) {
            throw new RuntimeException('AUDIT_IDENTITY_HMAC_KEY must be configured with at least 32 characters.');
        }

        if (hash_equals((string) config('app.key'), $key)) {
            throw new RuntimeException('AUDIT_IDENTITY_HMAC_KEY must be distinct from APP_KEY.');
        }
    }

    public function hash(string $submittedIdentity): string
    {
        return hash_hmac('sha256', $submittedIdentity, $this->key());
    }

    public function matches(string $submittedIdentity, string $storedHmac): bool
    {
        if (! preg_match('/^[0-9a-f]{64}$/', $storedHmac)) {
            return false;
        }

        return hash_equals($this->hash($submittedIdentity), $storedHmac);
    }

    private function key(): string
    {
        self::assertConfigured();
        $key = config('audit.identity_hmac_key');

        return $key;
    }
}
