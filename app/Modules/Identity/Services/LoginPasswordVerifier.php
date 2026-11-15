<?php

namespace App\Modules\Identity\Services;

use App\Models\User;
use Illuminate\Contracts\Hashing\Hasher;

class LoginPasswordVerifier
{
    /**
     * Public dummy bcrypt hash at the application's default cost (12).
     * The plaintext is intentionally not needed; this is only a timing equalizer.
     */
    public const DUMMY_HASH = '$2y$12$WO0nmXd.klwiGUN0TjSXmuW3O96lGl.3fMlFmXhwSBFQrXTWgby1a';

    public function __construct(private readonly Hasher $hasher) {}

    public function verify(?User $user, string $password): bool
    {
        $hash = $user?->getAuthPassword() ?? self::DUMMY_HASH;
        $matches = $this->hasher->check($password, $hash);

        return $user !== null && $matches;
    }
}
