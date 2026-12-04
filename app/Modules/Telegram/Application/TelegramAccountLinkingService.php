<?php

namespace App\Modules\Telegram\Application;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

final class TelegramAccountLinkingService
{
    public function start(int $userId): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $now = now();

        DB::transaction(function () use ($userId, $token, $otp, $now): void {
            DB::table('telegram_link_operations')->where('user_id', $userId)
                ->whereNull('consumed_at')->update(['consumed_at' => $now, 'updated_at' => $now]);
            DB::table('telegram_link_operations')->insert([
                'user_id' => $userId,
                'token_hash' => hash('sha256', $token),
                'otp_hash' => hash('sha256', $otp),
                'expires_at' => $now->copy()->addMinutes(10),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        $username = ltrim((string) config('services.telegram.bot_username'), '@');
        $url = $username === '' ? null : 'https://t.me/'.$username.'?start='.$token;

        return ['otp' => $otp, 'deep_link' => $url, 'expires_at' => $now->copy()->addMinutes(10)];
    }

    public function cancel(int $userId): void
    {
        DB::table('telegram_link_operations')->where('user_id', $userId)->whereNull('consumed_at')
            ->update(['consumed_at' => now(), 'updated_at' => now()]);
    }

    public function unlink(int $userId): void
    {
        DB::table('telegram_accounts')->where('user_id', $userId)->delete();
        $this->cancel($userId);
    }

    public function linked(int $userId): bool
    {
        return DB::table('telegram_accounts')->where('user_id', $userId)->exists();
    }

    public function pendingExpiresAt(int $userId): ?CarbonImmutable
    {
        $expiresAt = DB::table('telegram_link_operations')->where('user_id', $userId)
            ->whereNull('consumed_at')->orderByDesc('id')->value('expires_at');

        return is_string($expiresAt) ? CarbonImmutable::parse($expiresAt, config('app.timezone')) : null;
    }

    public function completeWithToken(int $telegramId, string $token): bool
    {
        return $this->complete($telegramId, 'token_hash', hash('sha256', $token));
    }

    public function completeWithOtp(int $telegramId, string $otp): bool
    {
        if (preg_match('/\A[0-9]{6}\z/D', $otp) !== 1) {
            return false;
        }
        $key = 'telegram-link-otp:'.hash('sha256', (string) $telegramId);
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return false;
        }
        RateLimiter::hit($key, 600);

        return $this->complete($telegramId, 'otp_hash', hash('sha256', $otp));
    }

    private function complete(int $telegramId, string $column, string $hash): bool
    {
        return DB::transaction(function () use ($telegramId, $column, $hash): bool {
            $operation = DB::table('telegram_link_operations')->where($column, $hash)
                ->whereNull('consumed_at')->where('expires_at', '>', now())->where('attempt_count', '<', 5)->lockForUpdate()->first();
            if ($operation === null) {
                return false;
            }
            if (DB::table('telegram_accounts')->where('telegram_id', $telegramId)->exists()) {
                DB::table('telegram_link_operations')->where('id', $operation->id)->update(['consumed_at' => now(), 'updated_at' => now()]);

                return false;
            }

            DB::table('telegram_accounts')->insert([
                'user_id' => $operation->user_id,
                'telegram_id' => $telegramId,
                'linked_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('telegram_link_operations')->where('id', $operation->id)->update(['consumed_at' => now(), 'updated_at' => now()]);

            return true;
        });
    }

    public function failedAttemptForOtp(string $otp): void
    {
        if (preg_match('/\A[0-9]{6}\z/D', $otp) !== 1) {
            return;
        }
        DB::table('telegram_link_operations')->where('otp_hash', hash('sha256', $otp))
            ->whereNull('consumed_at')->where('attempt_count', '<', 5)
            ->update(['attempt_count' => DB::raw('attempt_count + 1'), 'updated_at' => now()]);
    }
}
