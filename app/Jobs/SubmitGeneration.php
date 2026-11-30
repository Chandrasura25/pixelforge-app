<?php

namespace App\Jobs;

use App\Models\Generation;
use App\Services\Pixelforge\GenerationUpdater;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

/**
 * Sends a generation to Pixelforge. Every attempt reuses the generation's uuid as the
 * Idempotency-Key, so a retry after a timeout returns the same generation instead of a second one.
 */
class SubmitGeneration implements ShouldQueue
{
    use Queueable;

    /** Retries are counted by us (submit_attempts) so we can honour Retry-After with release(). */
    public int $tries = 0;

    public const MAX_ATTEMPTS = 6;

    public function __construct(public int $generationId) {}

    public function handle(PixelforgeClient $client, GenerationUpdater $updater): void
    {
        $generation = Generation::find($this->generationId);
        if (! $generation || $generation->status !== Generation::SUBMITTING) {
            return; // already accepted (maybe a webhook beat us here) or finished
        }

        $generation->increment('submit_attempts');

        try {
            $response = $client->createGeneration($generation->uuid, array_filter([
                'prompt' => $generation->prompt,
                'size' => $generation->size,
                'quality' => $generation->quality,
                'reference_images' => $generation->reference_images ?: null,
                'metadata' => ['local_id' => $generation->uuid, 'user_id' => (string) $generation->user_id],
            ], fn ($v) => $v !== null));
        } catch (ConnectionException $e) {
            $this->retryOrGiveUp($generation, $updater, $this->retryDelay($generation), 'network_error', 'Could not reach Pixelforge.');

            return;
        }

        if ($response->status() === 202) {
            $updater->apply($generation, $response->json());

            return;
        }

        $error = $response->json('error') ?? [];
        $code = $error['code'] ?? 'http_'.$response->status();

        match ($code) {
            // Temporary: wait as long as Pixelforge asks, then try again with the same key.
            'rate_limit_exceeded', 'concurrency_limit_exceeded', 'overloaded' => $this->retryOrGiveUp(
                $generation, $updater,
                max((int) $response->header('Retry-After'), $this->retryDelay($generation)),
                $code, 'Pixelforge is busy right now. Please try again in a moment.'
            ),
            'content_policy_violation' => $updater->failLocally($generation, $code, 'This prompt was rejected by the content policy. You were not charged.'),
            'daily_limit_exceeded' => $updater->failLocally($generation, $code, 'The daily generation limit is used up. Please try again tomorrow (UTC). You were not charged.'),
            default => $this->unexpected($generation, $updater, $response->status(), $code, $error),
        };
    }

    private function retryOrGiveUp(Generation $generation, GenerationUpdater $updater, int $delay, string $code, string $message): void
    {
        if ($generation->submit_attempts >= self::MAX_ATTEMPTS) {
            $updater->failLocally($generation, $code, $message.' You were not charged.');

            return;
        }
        $this->release($delay);
    }

    /** Exponential backoff with a little jitter: 2s, 4s, 8s, 16s, 32s. */
    private function retryDelay(Generation $generation): int
    {
        return min(60, 2 ** max(1, $generation->submit_attempts)) + random_int(0, 1);
    }

    private function unexpected(Generation $generation, GenerationUpdater $updater, int $status, string $code, array $error): void
    {
        Log::error('Pixelforge rejected a generation', ['generation' => $generation->uuid, 'status' => $status, 'error' => $error]);
        $updater->failLocally($generation, $code, ($error['message'] ?? 'Pixelforge rejected the request.').' You were not charged.');
    }
}
