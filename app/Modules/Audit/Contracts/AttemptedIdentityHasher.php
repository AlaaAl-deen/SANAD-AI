<?php

namespace App\Modules\Audit\Contracts;

/**
 * Public boundary for pseudonymising attempted login identities.
 *
 * Identity depends on this contract only. The implementation is internal to
 * Audit and must never be imported across the module boundary.
 */
interface AttemptedIdentityHasher
{
    public function hash(string $submittedIdentity): string;

    public function matches(string $submittedIdentity, string $storedHmac): bool;
}
