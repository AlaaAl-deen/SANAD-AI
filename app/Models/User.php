<?php

namespace App\Models;

use App\Modules\Notifications\Contracts\AuthenticationEmailDispatcher;
use App\Modules\Notifications\Data\AuthenticationEmailMessage;
use App\Modules\Notifications\Data\AuthenticationEmailType;
use App\Support\Observability\CorrelationContext;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function canResetPassword(): bool
    {
        return $this->status === 'active';
    }

    public function sendPasswordResetNotification($token): void
    {
        app(AuthenticationEmailDispatcher::class)->send(new AuthenticationEmailMessage(
            AuthenticationEmailType::PasswordReset,
            $this->email,
            route('identity.password.reset', ['token' => $token]),
            new DateTimeImmutable(now('UTC')->addMinutes((int) config('auth.passwords.users.expire', 60))->toAtomString()),
            app(CorrelationContext::class)->id(),
        ));
    }
}
