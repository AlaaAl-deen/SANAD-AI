<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class SanctumTokenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['api', 'auth:sanctum'])->get('/api/v1/_test/me', function (Request $request) {
            return response()->json(['user_id' => $request->user()->id]);
        });
    }

    public function test_user_model_supports_personal_access_tokens(): void
    {
        $user = User::factory()->create();

        $newToken = $user->createToken('external-client', ['read'], now()->addDays(30));

        $this->assertDatabaseHas('personal_access_tokens', [
            'id' => $newToken->accessToken->id,
            'tokenable_id' => $user->id,
            'tokenable_type' => User::class,
            'name' => 'external-client',
        ]);
    }

    public function test_personal_access_token_authenticates_api_requests(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('external-client', ['read'])->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/_test/me')
            ->assertOk()
            ->assertJson([
                'user_id' => $user->id,
            ]);
    }

    public function test_personal_access_token_can_be_revoked_individually(): void
    {
        $user = User::factory()->create();
        $newToken = $user->createToken('external-client', ['read']);

        $newToken->accessToken->delete();

        $this->withHeader('Authorization', 'Bearer '.$newToken->plainTextToken)
            ->getJson('/api/v1/_test/me')
            ->assertUnauthorized();
    }

    public function test_expired_personal_access_token_is_rejected(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('external-client', ['read'], now()->subMinute())->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/_test/me')
            ->assertUnauthorized();
    }

    public function test_all_personal_access_tokens_can_be_revoked_for_security_operations(): void
    {
        $user = User::factory()->create();
        $user->createToken('client-a', ['read']);
        $user->createToken('client-b', ['read']);

        $this->assertSame(2, $user->tokens()->count());

        $user->tokens()->delete();

        $this->assertSame(0, $user->tokens()->count());
    }
}
