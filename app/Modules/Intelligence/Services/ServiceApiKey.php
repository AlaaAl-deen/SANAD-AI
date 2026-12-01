<?php

namespace App\Modules\Intelligence\Services;

/** Shared validation for the internal Laravel-to-Python credential. */
final class ServiceApiKey
{
    public static function isValid(mixed $value): bool
    {
        return is_string($value)
            && $value !== ''
            && trim($value) === $value
            && preg_match('/^[\x21-\x7E]+$/D', $value) === 1;
    }
}
