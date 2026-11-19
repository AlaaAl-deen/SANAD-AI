<?php

namespace App\Modules\Audit\Services;

use Illuminate\Support\Facades\Log;

/**
 * Reduces caller-supplied metadata to the approved flat, plaintext allowlist.
 *
 * Unknown and sensitive keys, nested values, and oversized values are
 * dropped. Dropped key names are logged at debug level; values are never
 * logged.
 */
class MetadataSanitizer
{
    public function sanitize(array $metadata): array
    {
        $config = config('audit.metadata', []);

        $allowedKeys = $config['allowed_keys'] ?? [];
        $deniedKeywords = $config['denied_keywords'] ?? [];
        $maxKeys = (int) ($config['max_keys'] ?? 20);
        $maxBytes = (int) ($config['max_bytes'] ?? 8192);
        $maxStringLength = (int) ($config['max_string_length'] ?? 500);

        $sanitized = [];
        $dropped = [];

        foreach ($metadata as $key => $value) {
            if (! is_string($key) || ! in_array($key, $allowedKeys, true)) {
                $dropped[] = (string) $key;

                continue;
            }

            if ($this->hasDeniedKeyword($key, $deniedKeywords)) {
                $dropped[] = $key;

                continue;
            }

            if (is_array($value) || is_object($value) || is_resource($value)) {
                $dropped[] = $key;

                continue;
            }

            if (! is_scalar($value) && $value !== null) {
                $dropped[] = $key;

                continue;
            }

            if (! $this->hasSafeValue($key, $value)) {
                $dropped[] = $key;

                continue;
            }

            if (is_string($value) && mb_strlen($value) > $maxStringLength) {
                $dropped[] = $key;

                continue;
            }

            $sanitized[$key] = $value;
        }

        if (count($sanitized) > $maxKeys) {
            $overflow = array_slice(array_keys($sanitized), $maxKeys);
            $dropped = array_merge($dropped, $overflow);
            $sanitized = array_slice($sanitized, 0, $maxKeys, true);
        }

        if ($sanitized !== [] && strlen((string) json_encode($sanitized)) > $maxBytes) {
            $dropped = array_merge($dropped, array_keys($sanitized));
            $sanitized = [];
        }

        if ($dropped !== []) {
            Log::debug('audit.metadata.fields_dropped', ['count' => count(array_unique($dropped))]);
        }

        return $sanitized;
    }

    private function hasDeniedKeyword(string $key, array $deniedKeywords): bool
    {
        // Match the reviewed denylist against the whole key, case-insensitively.
        // Unknown keys are dropped before this check, so the denylist only ever
        // acts on allowlisted keys. Substring matching would always drop the
        // approved "reason_code" key because it contains "code"; the reviewed
        // allowlist is the primary control and the denylist is a second guard
        // against an accidentally approved sensitive key.
        $normalized = strtolower($key);

        foreach ($deniedKeywords as $keyword) {
            if ($normalized === strtolower((string) $keyword)) {
                return true;
            }
        }

        return false;
    }

    private function hasSafeValue(string $key, mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (in_array($key, ['profile_id', 'caregiver_id', 'hold_id', 'retention_days', 'delivery_attempt', 'duration_ms'], true)) {
            return is_numeric($value) && (float) $value >= 0;
        }

        if (! is_string($value)) {
            return false;
        }

        return match ($key) {
            'error_class' => preg_match('/^\\\\?[A-Za-z_][A-Za-z0-9_\\\\]{0,190}$/', $value) === 1,
            'request_path' => str_starts_with($value, '/')
                && ! str_contains($value, '?')
                && preg_match('~^/[A-Za-z0-9_./{}-]{0,499}$~', $value) === 1,
            default => preg_match('/^[A-Za-z0-9_.:-]{1,500}$/', $value) === 1,
        };
    }
}
