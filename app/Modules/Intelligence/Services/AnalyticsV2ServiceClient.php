<?php

namespace App\Modules\Intelligence\Services;

use App\Modules\Intelligence\Application\AssistantTurnDeadline;
use App\Modules\Intelligence\Exceptions\AnalyticsConfigurationException;
use App\Modules\Intelligence\Exceptions\AnalyticsProcessingTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;
use RuntimeException;
use Throwable;

/** Secure, independently validated transport for the AI-03 V2 contract. */
final class AnalyticsV2ServiceClient
{
    private const ENDPOINT = '/api/v2/analytics';
    private const FAILURE_EVENT = 'intelligence.analytics_v2.upstream_failure';

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $sourceReferenceMap Current-request refs only.
     * @return array<string, mixed>
     */
    public function analyze(array $payload, array $sourceReferenceMap, ?AssistantTurnDeadline $deadline = null): array
    {
        $requestId = is_string($payload['request_id'] ?? null) ? $payload['request_id'] : null;
        try {
            $apiKey = config('services.intelligence.api_key');
            $baseUrl = (string) config('services.intelligence.base_url');
            if (! ServiceApiKey::isValid($apiKey) || ! $this->validBaseUrl($baseUrl)) {
                throw new AnalyticsConfigurationException('Analytics service request failed.');
            }
        } catch (Throwable $exception) {
            $this->logFailure('configuration_preflight', null, $requestId);
            throw $exception;
        }

        $configuredRequestTimeout = (float) config('services.intelligence.request_timeout', 12);
        $configuredConnectTimeout = (float) config('services.intelligence.connect_timeout', 2);
        $requestTimeout = $deadline?->boundedTimeout($configuredRequestTimeout) ?? $configuredRequestTimeout;
        $connectTimeout = $deadline?->boundedTimeout($configuredConnectTimeout) ?? $configuredConnectTimeout;

        try {
            $response = Http::baseUrl(rtrim($baseUrl, '/'))
                ->connectTimeout($connectTimeout)
                ->timeout($requestTimeout)
                ->acceptJson()
                ->asJson()
                ->withHeaders(['X-Service-API-Key' => $apiKey])
                ->post(self::ENDPOINT, $payload);
        } catch (ConnectionException) {
            $this->logFailure('connection', null, $requestId);
            throw new RuntimeException('Analytics service request failed.');
        } catch (Throwable) {
            $this->logFailure('unknown', null, $requestId);
            throw new RuntimeException('Analytics service request failed.');
        }

        if (! $response->successful()) {
            $this->logFailure('http_status', $response->status(), $requestId);
            if ($response->status() === 504 && $this->isProcessingTimeout($response->body())) {
                throw new AnalyticsProcessingTimeoutException;
            }

            throw new RuntimeException('Analytics service request failed.');
        }

        try {
            $decoded = json_decode($response->body(), flags: JSON_THROW_ON_ERROR);
            return (new AnalyticsV2ResponseValidator)->validate($decoded, $payload, $sourceReferenceMap);
        } catch (JsonException|RuntimeException $exception) {
            $this->logFailure('invalid_contract', $response->status(), $requestId);
            throw new RuntimeException('Analytics service returned an invalid response.');
        } catch (Throwable) {
            $this->logFailure('invalid_contract', $response->status(), $requestId);
            throw new RuntimeException('Analytics service returned an invalid response.');
        }
    }

    private function validBaseUrl(string $baseUrl): bool
    {
        if (! app()->environment('production')) {
            return $baseUrl !== '' && filter_var($baseUrl, FILTER_VALIDATE_URL) !== false;
        }
        $parts = parse_url($baseUrl);
        return filter_var($baseUrl, FILTER_VALIDATE_URL) !== false
            && is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && is_string($parts['host'] ?? null)
            && $parts['host'] !== '';
    }

    private function isProcessingTimeout(string $body): bool
    {
        try {
            $decoded = json_decode($body, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }
        return is_object($decoded) && is_object($decoded->error ?? null)
            && ($decoded->error->code ?? null) === 'processing_timeout';
    }

    private function logFailure(string $category, ?int $status, ?string $requestId): void
    {
        $context = ['category' => $category];
        if ($status !== null) {
            $context['http_status'] = $status;
        }
        if (is_string($requestId) && preg_match('/^[0-9a-fA-F-]{36}$/D', $requestId) === 1) {
            $context['correlation_id'] = $requestId;
        }
        try {
            Log::warning(self::FAILURE_EVENT, $context);
        } catch (Throwable) {
            // Logging must not change request failure behavior.
        }
    }
}
