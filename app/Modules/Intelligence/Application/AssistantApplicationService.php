<?php

namespace App\Modules\Intelligence\Application;

use App\Modules\Intelligence\Services\AssistantServiceClient;

/** Orchestrates smart-summary generation from a validated analytics response. */
final class AssistantApplicationService
{
    public function __construct(
        private readonly AssistantFactBuilder $factBuilder,
        private readonly AssistantServiceClient $client,
    ) {}

    /**
     * @param  array<string, mixed>  $validatedAnalytics
     * @return array<string, mixed>
     */
    public function summarize(array $validatedAnalytics): array
    {
        $request = $this->factBuilder->build($validatedAnalytics);

        return $this->client->respond($request);
    }
}
