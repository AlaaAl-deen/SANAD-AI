<?php

namespace Tests\Feature\Observability;

use App\Support\Observability\CorrelationContext;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class CorrelationIdTest extends TestCase
{
    public function test_web_responses_carry_a_generated_correlation_header(): void
    {
        $response = $this->get('/up');

        $response->assertOk();

        $id = $response->headers->get('X-Correlation-ID');

        $this->assertNotNull($id);
        $this->assertTrue(Str::isUuid($id));
        $this->assertSame('7', substr($id, 14, 1));
    }

    public function test_api_responses_carry_a_generated_correlation_header(): void
    {
        $response = $this->getJson('/api/v1/health');

        $response->assertOk();
        $this->assertTrue(Str::isUuid((string) $response->headers->get('X-Correlation-ID')));
    }

    public function test_a_client_supplied_correlation_header_is_ignored(): void
    {
        $response = $this->withHeader('X-Correlation-ID', 'attacker-supplied-id')->get('/up');

        $returned = (string) $response->headers->get('X-Correlation-ID');

        $this->assertNotSame('attacker-supplied-id', $returned);
        $this->assertTrue(Str::isUuid($returned));
    }

    public function test_each_request_receives_a_different_correlation_id(): void
    {
        $first = $this->get('/up')->headers->get('X-Correlation-ID');
        $second = $this->get('/up')->headers->get('X-Correlation-ID');

        $this->assertNotSame($first, $second);
    }

    public function test_the_context_is_cleared_after_the_request(): void
    {
        $this->get('/up');

        $this->assertNull(app(CorrelationContext::class)->current());
    }

    public function test_the_correlation_id_is_added_to_the_log_context(): void
    {
        Log::spy();

        $response = $this->get('/up');
        $id = (string) $response->headers->get('X-Correlation-ID');

        Log::shouldHaveReceived('withContext')
            ->with(['correlation_id' => $id])
            ->once();
    }

    public function test_the_context_is_available_to_application_code_during_the_request(): void
    {
        Route::get('/_test/correlation', function () {
            return response()->json([
                'context' => app(CorrelationContext::class)->current(),
            ]);
        });

        $response = $this->getJson('/_test/correlation');
        $id = (string) $response->headers->get('X-Correlation-ID');

        $this->assertSame($id, $response->json('context'));
    }
}
