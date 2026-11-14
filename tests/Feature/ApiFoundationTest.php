<?php

namespace Tests\Feature;

use App\Http\Middleware\ForceJsonResponse;
use App\Models\User;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use RuntimeException;
use Tests\TestCase;

class ApiFoundationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('api')->post('/api/v1/_test/validation', function (Request $request) {
            $request->validate([
                'name' => ['required', 'string'],
            ]);

            return response()->json(['valid' => true]);
        });

        Route::middleware(['api', 'auth:sanctum'])->get('/api/v1/_test/protected', function (Request $request) {
            return response()->json(['user_id' => $request->user()->id]);
        });

        Route::middleware(['api', 'auth:sanctum'])->get('/api/v1/_test/forbidden', function () {
            abort(403, 'Forbidden.');
        });

        Route::middleware('api')->get('/api/v1/_test/server-error', function () {
            throw new RuntimeException('Sensitive internal detail.');
        });
    }

    public function test_health_endpoint_is_registered_under_api_v1(): void
    {
        $this->assertTrue(Route::has('api.v1.health'));
        $this->assertSame(url('/api/v1/health'), route('api.v1.health'));

        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJson([
                'status' => 'ok',
                'version' => 'v1',
            ]);
    }

    public function test_unknown_api_route_returns_json_404(): void
    {
        $this->get('/api/v1/does-not-exist')
            ->assertNotFound()
            ->assertHeader('content-type', 'application/json')
            ->assertJson([
                'message' => 'Not Found.',
            ]);
    }

    public function test_unauthenticated_api_request_returns_json_401_without_accept_header(): void
    {
        $this->get('/api/v1/_test/protected')
            ->assertUnauthorized()
            ->assertHeader('content-type', 'application/json')
            ->assertJson([
                'message' => 'Unauthenticated.',
            ]);
    }

    public function test_validation_errors_return_json_422(): void
    {
        $this->post('/api/v1/_test/validation', [])
            ->assertUnprocessable()
            ->assertHeader('content-type', 'application/json')
            ->assertJsonValidationErrors('name');
    }

    public function test_unauthorized_api_request_returns_json_403(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-client', ['read'])->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->get('/api/v1/_test/forbidden')
            ->assertForbidden()
            ->assertHeader('content-type', 'application/json')
            ->assertJson([
                'message' => 'Forbidden.',
            ]);
    }

    public function test_unexpected_server_errors_do_not_expose_internal_details(): void
    {
        config(['app.debug' => false]);

        $this->get('/api/v1/_test/server-error')
            ->assertInternalServerError()
            ->assertHeader('content-type', 'application/json')
            ->assertJson([
                'message' => 'Server Error',
            ])
            ->assertDontSee('Sensitive internal detail.');
    }

    public function test_default_sanctum_user_endpoint_is_not_exposed(): void
    {
        $this->getJson('/api/v1/user')->assertNotFound();
    }

    public function test_method_not_allowed_api_requests_return_json(): void
    {
        $this->post('/api/v1/health')
            ->assertStatus(405)
            ->assertHeader('content-type', 'application/json');
    }

    public function test_api_middleware_foundation_does_not_enable_stateful_spa_authentication(): void
    {
        $globalMiddleware = app(Kernel::class)->getGlobalMiddleware();
        $apiMiddleware = app('router')->getMiddlewareGroups()['api'];

        $this->assertContains(ForceJsonResponse::class, $globalMiddleware);
        $this->assertContains('throttle:api', $apiMiddleware);
        $this->assertNotContains(EnsureFrontendRequestsAreStateful::class, $apiMiddleware);
        $this->assertFalse(Route::has('sanctum.csrf-cookie'));
        $this->assertNotNull(app(RateLimiter::class)->limiter('api'));
    }

    public function test_configured_api_rate_limit_is_applied(): void
    {
        config([
            'api.rate_limit.max_attempts' => 1,
            'api.rate_limit.decay_seconds' => 60,
            'api.rate_limit.by' => 'ip',
        ]);

        $this->getJson('/api/v1/health')->assertOk();
        $this->getJson('/api/v1/health')
            ->assertStatus(429)
            ->assertHeader('content-type', 'application/json');
    }

    public function test_sanctum_personal_access_tokens_expire_after_thirty_days(): void
    {
        $this->assertSame(60 * 24 * 30, config('sanctum.expiration'));
    }

    public function test_web_authentication_remains_session_based(): void
    {
        $this->assertSame('web', config('auth.defaults.guard'));
        $this->assertSame('session', config('auth.guards.web.driver'));

        $this->get('/')->assertOk();
    }
}
