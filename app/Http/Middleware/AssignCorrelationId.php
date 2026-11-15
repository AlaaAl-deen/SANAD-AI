<?php

namespace App\Http\Middleware;

use App\Support\Observability\CorrelationContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Assigns a fresh internal correlation ID to every request.
 *
 * Any client-supplied X-Correlation-ID header is ignored: a new UUIDv7 is
 * always generated. The ID is added to the log context and returned to the
 * caller for support purposes.
 */
class AssignCorrelationId
{
    public function __construct(private readonly CorrelationContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->forget();

        $correlationId = $this->context->id();

        Log::withContext(['correlation_id' => $correlationId]);

        try {
            $response = $next($request);
        } finally {
            $this->context->forget();
        }

        $response->headers->set('X-Correlation-ID', $correlationId);

        return $response;
    }
}
