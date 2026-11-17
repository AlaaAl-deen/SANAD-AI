<?php

namespace App\Modules\Identity\Services;

use App\Models\User;
use App\Modules\Identity\Events\UserRegistrationCompleted;
use App\Modules\Identity\Models\PendingRegistration;
use App\Modules\Notifications\Contracts\AuthenticationEmailDispatcher;
use App\Modules\Notifications\Data\AuthenticationEmailMessage;
use App\Modules\Notifications\Data\AuthenticationEmailType;
use App\Support\Observability\CorrelationContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class RegistrationService
{
    public function __construct(
        private readonly AuthenticationEmailDispatcher $emails,
        private readonly CorrelationContext $correlation,
    ) {}

    public function start(string $email): void
    {
        $token = Str::random(64);
        $pendingId = null;
        $expiresAt = null;
        $isInitialRegistration = false;

        try {
            DB::transaction(function () use ($email, $token, &$pendingId, &$expiresAt, &$isInitialRegistration): void {
                if (User::query()->where('email', $email)->exists()) {
                    return;
                }

                $pending = PendingRegistration::query()->where('email', $email)->lockForUpdate()->first();

                if ($pending !== null && $pending->registration_expires_at->lessThanOrEqualTo(now('UTC'))) {
                    $pending->delete();
                    $pending = null;
                }

                if ($pending === null) {
                    $isInitialRegistration = true;
                    $pending = PendingRegistration::query()->create([
                        'email' => $email,
                        'registration_expires_at' => now('UTC')->addHours(24),
                        'resend_count' => 0,
                    ]);
                }

                // The initial verification email is not a user-initiated resend.
                // Keep the persisted counter scoped to resends only.
                $nextRequest = $isInitialRegistration ? 0 : $pending->resend_count + 1;
                $cooldownHours = match ($nextRequest) {
                    3 => 6,
                    4 => 12,
                    5 => 24,
                    default => 0,
                };

                if ($nextRequest > 5) {
                    return;
                }

                if ($cooldownHours > 0 && $pending->last_sent_at?->copy()->addHours($cooldownHours)->isFuture()) {
                    return;
                }

                $pending->forceFill([
                    'token_hash' => hash('sha256', $token),
                    'token_expires_at' => now('UTC')->addMinutes(10),
                    'registration_expires_at' => $pending->registration_expires_at,
                    'resend_count' => $nextRequest,
                    'last_sent_at' => now('UTC'),
                    'verified_at' => null,
                ])->save();

                $pendingId = $pending->id;
                $expiresAt = $pending->token_expires_at->toDateTimeImmutable();
            });
        } catch (QueryException $exception) {
            // A concurrent first request may win the unique-email race. The
            // response stays generic and never creates a second pending row.
            if ($this->isUniqueViolation($exception)) {
                return;
            }

            throw $exception;
        }

        if ($pendingId === null || $expiresAt === null) {
            return;
        }

        $pending = PendingRegistration::query()->find($pendingId);

        if ($pending === null) {
            return;
        }

        try {
            $this->emails->send(new AuthenticationEmailMessage(
                AuthenticationEmailType::Verification,
                $pending->email,
                route('identity.verification.show', ['token' => $token]),
                $expiresAt,
                $this->correlation->id(),
            ));
        } catch (Throwable $exception) {
            Log::channel(config('audit.operations_channel', 'operations'))->error(
                'identity.registration_email_queue_failed',
                ['error_class' => $exception::class, 'correlation_id' => $this->correlation->id()],
            );
        }
    }

    public function findValidToken(string $token): ?PendingRegistration
    {
        $pending = PendingRegistration::query()
            ->where('token_hash', hash('sha256', $token))
            ->whereNull('verified_at')
            ->where('token_expires_at', '>', now('UTC'))
            ->where('registration_expires_at', '>', now('UTC'))
            ->first();

        return $pending;
    }

    public function confirm(string $token): ?PendingRegistration
    {
        return DB::transaction(function () use ($token): ?PendingRegistration {
            $pending = PendingRegistration::query()
                ->where('token_hash', hash('sha256', $token))
                ->lockForUpdate()
                ->first();

            if ($pending === null || $pending->verified_at !== null || $pending->token_expires_at?->lessThanOrEqualTo(now('UTC')) || $pending->registration_expires_at->lessThanOrEqualTo(now('UTC'))) {
                return null;
            }

            $pending->forceFill([
                'verified_at' => now('UTC'),
                'token_hash' => null,
                'token_expires_at' => null,
            ])->save();

            return $pending;
        });
    }

    public function createUserFromPending(int $pendingId, string $password): ?User
    {
        return DB::transaction(function () use ($pendingId, $password): ?User {
            $pending = PendingRegistration::query()->whereKey($pendingId)->lockForUpdate()->first();

            if ($pending === null || $pending->verified_at === null || $pending->registration_expires_at->lessThanOrEqualTo(now('UTC'))) {
                return null;
            }

            if (User::query()->where('email', $pending->email)->exists()) {
                $pending->delete();

                return null;
            }

            $user = User::query()->forceCreate([
                'email' => $pending->email,
                'password' => $password,
                'email_verified_at' => now('UTC'),
            ]);

            $pending->delete();

            event(new UserRegistrationCompleted(
                user_id: (int) $user->getKey(),
                occurred_at: now('UTC')->toDateTimeImmutable(),
            ));

            return $user;
        });
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        $sqlState = (string) $exception->getCode();
        $driverCode = $exception->errorInfo[1] ?? null;

        return in_array($sqlState, ['23000', '23505'], true) || in_array((int) $driverCode, [19, 1062], true);
    }
}
