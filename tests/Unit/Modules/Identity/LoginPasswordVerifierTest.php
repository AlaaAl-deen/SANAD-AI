<?php

namespace Tests\Unit\Modules\Identity;

use App\Models\User;
use App\Modules\Identity\Services\LoginPasswordVerifier;
use Illuminate\Contracts\Hashing\Hasher;
use Mockery;
use Tests\TestCase;

class LoginPasswordVerifierTest extends TestCase
{
    public function test_nonexistent_account_still_performs_a_bcrypt_check(): void
    {
        $hasher = Mockery::mock(Hasher::class);
        $hasher->shouldReceive('check')
            ->once()
            ->with('incorrect password', LoginPasswordVerifier::DUMMY_HASH)
            ->andReturn(false);

        $this->assertFalse((new LoginPasswordVerifier($hasher))->verify(null, 'incorrect password'));
    }

    public function test_existing_account_uses_its_hash_for_the_same_check_path(): void
    {
        $user = new User;
        $user->setRawAttributes(['password' => 'stored-password-hash']);
        $hasher = Mockery::mock(Hasher::class);
        $hasher->shouldReceive('check')
            ->once()
            ->with('incorrect password', 'stored-password-hash')
            ->andReturn(false);

        $this->assertFalse((new LoginPasswordVerifier($hasher))->verify($user, 'incorrect password'));
    }
}
