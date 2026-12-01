<?php

namespace App\Modules\Intelligence\Application;

use Illuminate\Contracts\Auth\Authenticatable;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Signs one short-lived, patient-scoped semantic reference for a follow-up turn. */
final class AssistantConversationContext
{
    private const REFERENCE = 'blood_glucose_average';
    private const TTL_SECONDS = 900;

    public static function isGlucoseWeeklyFollowUp(string $question): bool
    {
        $value = mb_strtolower($question, 'UTF-8');
        $value = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $value) ?? $value;
        $value = strtr($value, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه']);
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $week = false;
        for ($i = 0; $i < count($tokens) - 1; $i++) {
            if (in_array($tokens[$i], ['الاسبوع', 'اسبوع', 'بالاسبوع', 'للاسبوع'], true)
                && in_array($tokens[$i + 1], ['الماضي', 'الماضيه', 'السابق', 'السابقه'], true)) $week = true;
        }
        if (! $week) return false;
        foreach ($tokens as $token) {
            if (in_array($token, ['قارنها', 'قارنهم', 'قارنه', 'مقارنتها', 'مقارنته'], true)) return true;
        }
        return false;
    }

    public function issue(Authenticatable $principal, int $patientId): string
    {
        $payload = [
            'v' => 1,
            'ref' => self::REFERENCE,
            'scope' => $this->scope($principal, $patientId),
            'nonce' => bin2hex(random_bytes(16)),
            'exp' => CarbonImmutable::now('UTC')->timestamp + self::TTL_SECONDS,
        ];
        $encoded = $this->encode(json_encode($payload, JSON_THROW_ON_ERROR));
        return $encoded.'.'.$this->signature($encoded);
    }

    public function resolve(?string $token, Authenticatable $principal, int $patientId): ?string
    {
        if (! is_string($token) || substr_count($token, '.') !== 1) return null;
        [$encoded, $signature] = explode('.', $token, 2);
        if ($encoded === '' || ! hash_equals($this->signature($encoded), $signature)) return null;
        $json = $this->decode($encoded);
        if ($json === null) return null;
        try { $payload = json_decode($json, true, 8, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { return null; }
        if (! is_array($payload) || ($payload['v'] ?? null) !== 1
            || ($payload['ref'] ?? null) !== self::REFERENCE
            || ! is_int($payload['exp'] ?? null) || $payload['exp'] <= CarbonImmutable::now('UTC')->timestamp
            || ! is_string($payload['nonce'] ?? null) || preg_match('/^[a-f0-9]{32}$/D', $payload['nonce']) !== 1
            || ! is_string($payload['scope'] ?? null)
            || ! hash_equals($this->scope($principal, $patientId), $payload['scope'])) return null;

        // Cache::add maps to a backend's atomic add-if-absent primitive. Reject
        // local or failover stores: they cannot guarantee one winner across workers.
        $driver = config('cache.stores.'.config('cache.default').'.driver');
        if (! in_array($driver, ['database', 'redis', 'memcached', 'dynamodb'], true)) return null;
        $remainingSeconds = (int) floor($payload['exp'] - (float) CarbonImmutable::now('UTC')->format('U.u'));
        if ($remainingSeconds < 1) return null;
        $cacheKey = 'assistant-context-consumed:'.hash_hmac('sha256', $payload['nonce'], $this->key());
        try {
            $cache = Cache::store();
            $store = $cache->getStore();
            $atomicBackend = match ($driver) {
                'database' => $store instanceof \Illuminate\Cache\DatabaseStore,
                'redis' => $store instanceof \Illuminate\Cache\RedisStore,
                'memcached' => $store instanceof \Illuminate\Cache\MemcachedStore,
                'dynamodb' => $store instanceof \Illuminate\Cache\DynamoDbStore,
                default => false,
            };
            if (! $atomicBackend || ! $cache->add($cacheKey, true, $remainingSeconds)) return null;
        } catch (Throwable) {
            return null;
        }
        return self::REFERENCE;
    }

    private function scope(Authenticatable $principal, int $patientId): string
    {
        return hash_hmac('sha256', 'assistant-context|'.(string) $principal->getAuthIdentifier().'|'.$patientId, $this->key());
    }

    private function signature(string $encoded): string { return hash_hmac('sha256', $encoded, $this->key()); }
    private function key(): string { return (string) config('app.key'); }
    private function encode(string $value): string { return rtrim(strtr(base64_encode($value), '+/', '-_'), '='); }

    private function decode(string $value): ?string
    {
        $standard = strtr($value, '-_', '+/');
        $standard .= str_repeat('=', (4 - strlen($standard) % 4) % 4);
        $decoded = base64_decode($standard, true);
        return $decoded === false ? null : $decoded;
    }
}
