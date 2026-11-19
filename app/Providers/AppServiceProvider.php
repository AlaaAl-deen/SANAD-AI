<?php

namespace App\Providers;

use App\Models\User;
use App\Modules\Identity\Models\PendingRegistration;
use App\Support\Observability\CorrelationContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(CorrelationContext::class, fn () => new CorrelationContext);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->registerApiRateLimiter();
        $this->registerIdentityRegistrationLimiter();
        $this->registerSecurityRateLimiters();
    }

    private function registerIdentityRegistrationLimiter(): void
    {
        RateLimiter::for('identity-registration', function (Request $request): Limit {
            $submittedIdentity = $request->input('email');
            $identity = is_string($submittedIdentity) ? $submittedIdentity : '';
            $identity = User::query()->where('email', $identity)->value('email')
                ?? PendingRegistration::query()->where('email', $identity)->value('email')
                ?? $identity;
            $key = hash_hmac('sha256', $identity."\0".(string) $request->ip(), (string) config('app.key'));

            return Limit::perMinute(5)->by($key);
        });
    }

    /**
     * Register the named API rate limiter used by the API middleware group.
     *
     * No request limit is applied until an approved policy is configured.
     */
    private function registerApiRateLimiter(): void
    {
        RateLimiter::for('api', function (Request $request) {
            $definition = config('api.rate_limit');

            $definition = is_array($definition) ? $definition : [];

            $maxAttempts = filter_var(
                $definition['max_attempts'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]],
            );

            if ($maxAttempts === false) {
                $maxAttempts = 60;
            }

            $decaySeconds = filter_var(
                $definition['decay_seconds'] ?? 60,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]],
            );

            if ($decaySeconds === false) {
                $decaySeconds = 60;
            }

            // Laravel has no perSeconds() factory; the Limit constructor's
            // decaySeconds argument is the supported arbitrary second window.
            $limit = new Limit('', $maxAttempts, $decaySeconds);

            if (($definition['by'] ?? 'ip') !== 'user') {
                return $limit->by($request->ip());
            }

            // throttle:api runs before route auth middleware, so resolve the
            // API guard explicitly to key authenticated token requests by user.
            return $limit->by(
                $request->user('sanctum')?->getAuthIdentifier() ?? $request->ip(),
            );
        });
    }

    private function registerSecurityRateLimiters(): void
    {
        foreach ([
            'identity-verification' => 10,
            'identity-password-reset' => 5,
            'identity-password-reset-confirm' => 10,
            'identity-registration-password' => 5,
            'patient-lookup' => 30,
            'care-network-write' => 20,
            'care-network-create' => 5,
        ] as $name => $maxAttempts) {
            RateLimiter::for($name, static function (Request $request) use ($maxAttempts): Limit {
                return Limit::perMinute($maxAttempts)->by($request->ip() ?? 'unknown');
            });
        }
    }
}
