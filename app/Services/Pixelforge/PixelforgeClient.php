<?php

namespace App\Services\Pixelforge;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class PixelforgeClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $apiKey,
    ) {}

    /** Current rates and token rules. Public, changes rarely: cached for 10 minutes. */
    public function pricing(): array
    {
        return Cache::remember('pixelforge.pricing', 600, fn () => Http::baseUrl($this->baseUrl)
            ->acceptJson()->timeout(10)->retry(2, 500, throw: false)
            ->get('/pricing')->throw()->json());
    }

    /** POST /generations. Returns the raw response so the caller can branch on status and error code. */
    public function createGeneration(string $idempotencyKey, array $params): Response
    {
        return $this->http()
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->post('/generations', $params);
    }

    public function getGeneration(string $id): Response
    {
        return $this->http()->get("/generations/{$id}");
    }

    public function usage(string $startDate, string $endDate): Response
    {
        return $this->http()->get('/usage', ['start_date' => $startDate, 'end_date' => $endDate]);
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withToken((string) $this->apiKey)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15);
    }
}
