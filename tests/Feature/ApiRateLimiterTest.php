<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApiRateLimiterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['api', 'auth:sanctum'])->get('/api/v1/_test/rate-limited-user', function () {
            return response()->json(['ok' => true]);
        });

        $this->resetRateLimiterState();
    }

    public function test_default_configuration_enforces_a_modest_per_ip_api_limit(): void
    {
        $this->assertSame(60, config('api.rate_limit.max_attempts'));
        $this->assertSame(60, config('api.rate_limit.decay_seconds'));
        $this->assertSame('ip', config('api.rate_limit.by'));

        $this->resetRateLimiterState();

        for ($attempt = 1; $attempt <= 60; $attempt++) {
            $this->getJson('/api/v1/health')
                ->assertOk()
                ->assertHeader('X-RateLimit-Limit', '60');
        }

        $this->getJson('/api/v1/health')->assertStatus(429);
    }

    public function test_configured_limit_allows_requests_up_to_maximum(): void
    {
        $this->configureRateLimit(3, 60, 'ip');
        $this->resetRateLimiterState();

        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '3')
            ->assertHeader('X-RateLimit-Remaining', '2');

        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertHeader('X-RateLimit-Remaining', '1');

        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertHeader('X-RateLimit-Remaining', '0');
    }

    public function test_request_beyond_configured_limit_is_throttled(): void
    {
        $this->configureRateLimit(2, 60, 'ip');
        $this->resetRateLimiterState();

        $this->getJson('/api/v1/health')->assertOk();
        $this->getJson('/api/v1/health')->assertOk();

        $this->getJson('/api/v1/health')
            ->assertStatus(429)
            ->assertHeader('content-type', 'application/json')
            ->assertHeader('Retry-After')
            ->assertHeader('X-RateLimit-Remaining', '0');
    }

    public function test_configured_decay_seconds_defines_the_rate_limit_window(): void
    {
        $this->configureRateLimit(1, 2, 'ip');
        $this->resetRateLimiterState();

        $this->getJson('/api/v1/health')->assertOk();

        $this->getJson('/api/v1/health')->assertStatus(429);

        $this->travel(1)->seconds();

        $this->getJson('/api/v1/health')->assertStatus(429);

        $this->travel(2)->seconds();

        $this->getJson('/api/v1/health')->assertOk();
    }

    public function test_requests_are_keyed_by_ip_address(): void
    {
        $this->configureRateLimit(1, 60, 'ip');
        $this->resetRateLimiterState();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
            ->getJson('/api/v1/health')
            ->assertOk();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
            ->getJson('/api/v1/health')
            ->assertStatus(429);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.11'])
            ->getJson('/api/v1/health')
            ->assertOk();
    }

    public function test_requests_are_keyed_by_authenticated_user(): void
    {
        $this->configureRateLimit(1, 60, 'user');
        $this->resetRateLimiterState();

        $firstUser = User::factory()->create();
        $secondUser = User::factory()->create();

        $firstToken = $firstUser->createToken('first-client')->plainTextToken;
        $secondToken = $secondUser->createToken('second-client')->plainTextToken;

        $this->withToken($firstToken)
            ->getJson('/api/v1/_test/rate-limited-user')
            ->assertOk();

        $this->withToken($firstToken)
            ->getJson('/api/v1/_test/rate-limited-user')
            ->assertStatus(429);

        Auth::forgetGuards();

        $this->withToken($secondToken)
            ->getJson('/api/v1/_test/rate-limited-user')
            ->assertOk();

        $this->withToken($secondToken)
            ->getJson('/api/v1/_test/rate-limited-user')
            ->assertStatus(429);
    }

    public function test_user_keying_falls_back_to_ip_for_unauthenticated_requests(): void
    {
        $this->configureRateLimit(1, 60, 'user');
        $this->resetRateLimiterState();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->getJson('/api/v1/health')
            ->assertOk();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->getJson('/api/v1/health')
            ->assertStatus(429);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.11'])
            ->getJson('/api/v1/health')
            ->assertOk();
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidMaxAttempts(): array
    {
        return [
            'missing' => [null],
            'zero integer' => [0],
            'zero string' => ['0'],
            'negative integer' => [-1],
            'negative string' => ['-1'],
            'non-numeric string' => ['abc'],
            'empty string' => [''],
            'decimal string' => ['1.5'],
        ];
    }

    #[DataProvider('invalidMaxAttempts')]
    public function test_invalid_max_attempts_falls_back_to_the_safe_default_limit(mixed $maxAttempts): void
    {
        $this->configureRateLimit($maxAttempts);
        $this->resetRateLimiterState();

        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '60');
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidDecaySeconds(): array
    {
        return [
            'zero integer' => [0],
            'negative integer' => [-30],
            'non-numeric string' => ['abc'],
            'empty string' => [''],
        ];
    }

    #[DataProvider('invalidDecaySeconds')]
    public function test_invalid_decay_seconds_falls_back_to_the_default_window(mixed $decaySeconds): void
    {
        $this->configureRateLimit(2, $decaySeconds, 'ip');
        $this->resetRateLimiterState();

        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertHeader('X-RateLimit-Remaining', '1');

        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertHeader('X-RateLimit-Remaining', '0');

        $this->getJson('/api/v1/health')->assertStatus(429);
    }

    private function configureRateLimit(mixed $maxAttempts, mixed $decaySeconds = 60, string $by = 'ip'): void
    {
        config([
            'api.rate_limit.max_attempts' => $maxAttempts,
            'api.rate_limit.decay_seconds' => $decaySeconds,
            'api.rate_limit.by' => $by,
        ]);
    }

    private function resetRateLimiterState(): void
    {
        Cache::store()->flush();
    }

    public function test_sensitive_web_endpoints_use_server_side_rate_limiters(): void
    {
        $routeLimiters = [
            'identity.verification.confirm' => 'identity-verification',
            'identity.registration.password.store' => 'identity-registration-password',
            'identity.password.email' => 'identity-password-reset',
            'identity.password.update' => 'identity-password-reset-confirm',
            'usermanagement.patients.index' => 'patient-lookup',
            'care-network.invitations.store' => 'care-network-create',
            'care-network.requests.store' => 'care-network-create',
            'care-network.invitations.accept' => 'care-network-write',
            'care-network.requests.cancel' => 'care-network-write',
        ];

        foreach ($routeLimiters as $routeName => $limiter) {
            $route = Route::getRoutes()->getByName($routeName);

            $this->assertNotNull($route, $routeName);
            $this->assertContains('throttle:'.$limiter, $route->middleware(), $routeName);
        }
    }

    public function test_state_changing_web_endpoints_use_the_csrf_protected_web_group_and_non_get_methods(): void
    {
        $this->assertContains(PreventRequestForgery::class, app(Router::class)->getMiddlewareGroups()['web']);

        foreach ([
            'identity.register.store',
            'identity.verification.confirm',
            'identity.password.email',
            'identity.password.update',
            'usermanagement.patients.update',
            'care-network.invitations.store',
            'care-network.invitations.accept',
            'care-network.requests.store',
            'care-network.relationships.terminate',
            'notifications.read',
        ] as $routeName) {
            $route = Route::getRoutes()->getByName($routeName);

            $this->assertNotNull($route, $routeName);
            $this->assertNotContains('GET', $route->methods(), $routeName);
            $this->assertContains('web', $route->middleware(), $routeName);
        }
    }
}
