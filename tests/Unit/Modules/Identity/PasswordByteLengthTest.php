<?php

namespace Tests\Unit\Modules\Identity;

use App\Modules\Identity\Rules\PasswordByteLength;
use PHPUnit\Framework\TestCase;

class PasswordByteLengthTest extends TestCase
{
    public function test_seventy_two_utf8_bytes_are_accepted(): void
    {
        $errors = [];
        (new PasswordByteLength)->validate('password', str_repeat('é', 36), function (string $message) use (&$errors): void {
            $errors[] = $message;
        });

        $this->assertSame([], $errors);
    }

    public function test_more_than_seventy_two_utf8_bytes_are_rejected(): void
    {
        $errors = [];
        (new PasswordByteLength)->validate('password', str_repeat('é', 37), function (string $message) use (&$errors): void {
            $errors[] = $message;
        });

        $this->assertCount(1, $errors);
    }
}
