<?php

namespace App\Http\Controllers;

use App\Models\WebhookEvent;
use App\Services\Pixelforge\GenerationUpdater;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PixelforgeWebhookController
{
    private const TOLERANCE_SECONDS = 300;

    public function __invoke(Request $request, GenerationUpdater $updater): Response
    {
        $payload = $request->getContent(); // the raw body, before any JSON decoding

        if (! $this->validSignature($payload, (string) $request->header('Pixelforge-Signature'))) {
            return response('Invalid signature.', 400);
        }

        $event = json_decode($payload, true);
        if (! is_array($event) || empty($event['id'])) {
            return response('Malformed event.', 400);
        }

        try {
            // Recording the event and applying it are one transaction: if applying fails, the event
            // isn't recorded either, we answer 500, and Pixelforge retries it.
            DB::transaction(function () use ($event, $request, $updater) {
                $remote = $event['data']['object'] ?? null;

                WebhookEvent::create([
                    'event_id' => $event['id'],
                    'type' => $event['type'] ?? 'unknown',
                    'pixelforge_generation_id' => $remote['id'] ?? null,
                    'delivery_attempt' => (int) $request->header('Pixelforge-Delivery-Attempt') ?: null,
                    'payload' => $event,
                ]);

                if (! str_starts_with($event['type'] ?? '', 'generation.') || ! is_array($remote)) {
                    return; // ping or an event type we don't handle
                }

                $generation = $updater->find($remote);
                if (! $generation) {
                    // Not ours (another environment's key?). Recorded for inspection, nothing to apply.
                    Log::warning('Pixelforge webhook for an unknown generation', ['event' => $event['id']]);

                    return;
                }

                $updater->apply($generation, $remote);
            });
        } catch (UniqueConstraintViolationException) {
            // Already processed this event id: a duplicate delivery. Acknowledge and do nothing.
        }

        return response()->noContent();
    }

    private function validSignature(string $payload, string $header): bool
    {
        $secret = (string) config('services.pixelforge.webhook_secret');
        if ($secret === '' || $header === '') {
            return false;
        }

        $parts = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            $parts[$key] = $value;
        }

        $timestamp = (int) ($parts['t'] ?? 0);
        $expected = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);

        return hash_equals($expected, $parts['v1'] ?? '')
            && abs(time() - $timestamp) <= self::TOLERANCE_SECONDS;
    }
}
