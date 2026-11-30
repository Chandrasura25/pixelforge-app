<?php

namespace Tests\Feature;

use App\Jobs\SubmitGeneration;
use App\Models\CreditEntry;
use App\Models\Generation;
use App\Models\User;
use App\Services\Ledger;
use App\Services\Pixelforge\CostCalculator;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class PixelforgeTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test';

    private const RATES = ['input_text_tokens' => '5.00', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '12.50'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.pixelforge.webhook_secret' => self::SECRET, 'services.pixelforge.api_key' => 'pf_test']);
        Http::preventStrayRequests();
        Http::fake(['*/v1/pricing' => Http::response($this->pricing())]);
    }

    // ---------------------------------------------------------------- money

    public function test_money_round_trips_exact_decimals(): void
    {
        $this->assertSame(46_125_000, Money::toNanos('0.046125000'));
        $this->assertSame('0.046125000', Money::toDecimal(46_125_000));
        $this->assertSame('$0.046125', Money::format(46_125_000));
        $this->assertSame('$5.00', Money::format(5 * Money::NANOS_PER_DOLLAR));
    }

    public function test_provider_cost_matches_the_docs_example(): void
    {
        $usage = ['input_text_tokens' => 12, 'input_image_tokens' => 765, 'output_tokens' => 6450, 'reasoning_tokens' => 3184];
        $costs = new CostCalculator(2500);

        // 12x5 + 765x10 + 6450x40 + 3184x12.50 per 1M tokens = $0.305510000
        $this->assertSame('0.305510000', Money::toDecimal($costs->providerCost($usage, self::RATES)));
        // +25%, rounded up to the nanodollar
        $this->assertSame(381_887_500, $costs->charge(305_510_000));
    }

    public function test_estimate_maximum_matches_the_docs_worst_case(): void
    {
        $costs = new CostCalculator(2500);
        $estimate = $costs->estimate($this->pricing(), str_repeat('a', 400), '1536x1024', 'high', 2);

        // Docs: the most this generation can cost Pixelforge is $0.373875000.
        $this->assertSame($costs->charge(Money::toNanos('0.373875000')), $estimate['max']);
        $this->assertLessThan($estimate['max'], $estimate['min']);
    }

    // ---------------------------------------------------------------- webhooks

    public function test_succeeded_webhook_records_the_exact_charge_once(): void
    {
        [$user, $generation] = $this->acceptedGeneration();
        $event = $this->event('evt_1', 'generation.succeeded', $generation, 'succeeded');

        $this->sendWebhook($event)->assertNoContent();
        $this->sendWebhook($event)->assertNoContent(); // exact duplicate delivery

        $generation->refresh();
        $this->assertSame(Generation::SUCCEEDED, $generation->status);
        $this->assertSame(305_510_000, $generation->provider_cost_nanos);
        $this->assertSame(381_887_500, $generation->charge_nanos);
        $this->assertSame(1, CreditEntry::where('type', CreditEntry::CHARGE)->count());
        $this->assertSame(5 * Money::NANOS_PER_DOLLAR - 381_887_500, app(Ledger::class)->balance($user));
    }

    public function test_the_same_outcome_redelivered_under_a_new_event_id_is_not_charged_twice(): void
    {
        [$user, $generation] = $this->acceptedGeneration();

        $this->sendWebhook($this->event('evt_a', 'generation.succeeded', $generation, 'succeeded'));
        $this->sendWebhook($this->event('evt_b', 'generation.succeeded', $generation, 'succeeded'));

        $this->assertSame(1, CreditEntry::where('type', CreditEntry::CHARGE)->count());
        $this->assertSame(5 * Money::NANOS_PER_DOLLAR - 381_887_500, app(Ledger::class)->balance($user));
    }

    public function test_a_late_processing_event_never_moves_a_finished_generation_back(): void
    {
        [, $generation] = $this->acceptedGeneration();

        $this->sendWebhook($this->event('evt_2', 'generation.succeeded', $generation, 'succeeded'));
        $this->sendWebhook($this->event('evt_1', 'generation.processing', $generation, 'processing'));

        $this->assertSame(Generation::SUCCEEDED, $generation->refresh()->status);
    }

    public function test_failed_generation_is_free_and_releases_the_hold(): void
    {
        [$user, $generation] = $this->acceptedGeneration();

        $this->sendWebhook($this->event('evt_3', 'generation.failed', $generation, 'failed'));

        $generation->refresh();
        $this->assertSame(Generation::FAILED, $generation->status);
        $this->assertNull($generation->charge_nanos);
        $this->assertSame(5 * Money::NANOS_PER_DOLLAR, app(Ledger::class)->balance($user));
    }

    public function test_webhook_that_arrives_before_the_create_response_is_matched_by_metadata(): void
    {
        [, $generation] = $this->acceptedGeneration(pixelforgeId: null); // POST hasn't returned yet

        $this->sendWebhook($this->event('evt_4', 'generation.processing', $generation, 'processing', 'gen_early'));

        $generation->refresh();
        $this->assertSame('gen_early', $generation->pixelforge_id);
        $this->assertSame(Generation::PROCESSING, $generation->status);
    }

    public function test_bad_or_stale_signatures_are_rejected(): void
    {
        [, $generation] = $this->acceptedGeneration();
        $body = json_encode($this->event('evt_5', 'generation.succeeded', $generation, 'succeeded'));

        $this->call('POST', '/webhooks/pixelforge', [], [], [], ['HTTP_Pixelforge-Signature' => 't='.time().',v1=deadbeef', 'CONTENT_TYPE' => 'application/json'], $body)
            ->assertStatus(400);

        $old = time() - 3600;
        $sig = hash_hmac('sha256', "{$old}.{$body}", self::SECRET);
        $this->call('POST', '/webhooks/pixelforge', [], [], [], ['HTTP_Pixelforge-Signature' => "t={$old},v1={$sig}", 'CONTENT_TYPE' => 'application/json'], $body)
            ->assertStatus(400);

        $this->assertSame(Generation::QUEUED, $generation->refresh()->status);
    }

    // ---------------------------------------------------------------- submitting

    public function test_submit_retries_overloaded_with_the_same_idempotency_key(): void
    {
        [, $generation] = $this->acceptedGeneration(pixelforgeId: null);
        $keys = [];
        Http::fake([
            '*/v1/generations' => function ($request) use (&$keys, $generation) {
                $keys[] = $request->header('Idempotency-Key')[0];

                return count($keys) === 1
                    ? Http::response(['error' => ['type' => 'api_error', 'code' => 'overloaded', 'message' => 'busy']], 503, ['Retry-After' => '2'])
                    : Http::response($this->remote($generation, 'queued', 'gen_retry'), 202);
            },
        ]);

        (new SubmitGeneration($generation->id))->handle(app(\App\Services\Pixelforge\PixelforgeClient::class), app(\App\Services\Pixelforge\GenerationUpdater::class));
        $this->assertSame(Generation::SUBMITTING, $generation->refresh()->status);

        (new SubmitGeneration($generation->id))->handle(app(\App\Services\Pixelforge\PixelforgeClient::class), app(\App\Services\Pixelforge\GenerationUpdater::class));
        $generation->refresh();

        $this->assertSame([$generation->uuid, $generation->uuid], $keys);
        $this->assertSame('gen_retry', $generation->pixelforge_id);
        $this->assertSame(Generation::QUEUED, $generation->status);
    }

    public function test_content_policy_rejection_fails_without_charging(): void
    {
        [$user, $generation] = $this->acceptedGeneration(pixelforgeId: null);
        Http::fake(['*/v1/generations' => Http::response(['error' => ['type' => 'invalid_request_error', 'code' => 'content_policy_violation', 'message' => 'no']], 400)]);

        (new SubmitGeneration($generation->id))->handle(app(\App\Services\Pixelforge\PixelforgeClient::class), app(\App\Services\Pixelforge\GenerationUpdater::class));

        $this->assertSame(Generation::FAILED, $generation->refresh()->status);
        $this->assertSame(5 * Money::NANOS_PER_DOLLAR, app(Ledger::class)->balance($user));
    }

    public function test_cannot_generate_without_enough_credit(): void
    {
        Queue::fake();
        $user = User::factory()->create();

        $this->actingAs($user)->post('/generations', ['prompt' => 'a cat', 'size' => '1024x1024', 'quality' => 'high'])
            ->assertSessionHas('error');

        $this->assertSame(0, Generation::count());
        Queue::assertNothingPushed();
    }

    public function test_generating_holds_the_worst_case_price_and_queues_the_submit(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        app(Ledger::class)->purchase($user, Money::NANOS_PER_DOLLAR);

        $this->actingAs($user)->post('/generations', ['prompt' => 'a cat', 'size' => '1024x1024', 'quality' => 'low'])
            ->assertRedirect('/generations');

        $generation = Generation::sole();
        $this->assertSame(Money::NANOS_PER_DOLLAR - $generation->estimated_max_charge_nanos, app(Ledger::class)->balance($user));
        Queue::assertPushed(SubmitGeneration::class);
    }

    public function test_a_missed_webhook_is_recovered_by_polling_when_the_user_opens_their_history(): void
    {
        [$user, $generation] = $this->acceptedGeneration();
        Generation::whereKey($generation->id)->update(['status' => Generation::PROCESSING, 'updated_at' => now()->subMinutes(2)]);
        Http::fake([
            '*/v1/pricing' => Http::response($this->pricing()),
            '*/v1/generations/gen_1' => Http::response($this->remote($generation, 'succeeded')),
        ]);

        $this->actingAs($user)->get('/generations')->assertOk();

        $generation->refresh();
        $this->assertSame(Generation::SUCCEEDED, $generation->status);
        $this->assertSame(381_887_500, $generation->charge_nanos);
        $this->assertSame(5 * Money::NANOS_PER_DOLLAR - 381_887_500, app(Ledger::class)->balance($user));
    }

    // ---------------------------------------------------------------- helpers

    /** @return array{0: User, 1: Generation} */
    private function acceptedGeneration(?string $pixelforgeId = 'gen_1'): array
    {
        $user = User::factory()->create();
        $ledger = app(Ledger::class);
        $ledger->purchase($user, 5 * Money::NANOS_PER_DOLLAR);

        $generation = Generation::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'pixelforge_id' => $pixelforgeId,
            'prompt' => 'A lighthouse',
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => ['https://example.com/style.png'],
            'status' => $pixelforgeId ? Generation::QUEUED : Generation::SUBMITTING,
            'estimated_min_charge_nanos' => 300_000_000,
            'estimated_max_charge_nanos' => 470_000_000,
        ]);
        $ledger->hold($generation);

        return [$user, $generation];
    }

    private function remote(Generation $generation, string $status, ?string $id = null): array
    {
        return [
            'id' => $id ?? $generation->pixelforge_id,
            'object' => 'generation',
            'status' => $status,
            'prompt' => $generation->prompt,
            'size' => $generation->size,
            'quality' => $generation->quality,
            'reference_images' => $generation->reference_images,
            'metadata' => ['local_id' => $generation->uuid],
            'image_url' => $status === 'succeeded' ? 'https://pixelforge.test/img.png' : null,
            'image_url_expires_at' => $status === 'succeeded' ? now()->addDay()->toIso8601String() : null,
            'usage' => $status === 'succeeded' ? ['input_text_tokens' => 12, 'input_image_tokens' => 765, 'output_tokens' => 6450, 'reasoning_tokens' => 3184, 'total_tokens' => 10411] : null,
            'rates' => self::RATES,
            'error' => $status === 'failed' ? ['code' => 'generation_failed', 'message' => 'Could not draw it.'] : null,
            'created_at' => now()->toIso8601String(),
            'completed_at' => in_array($status, ['succeeded', 'failed']) ? now()->toIso8601String() : null,
        ];
    }

    private function event(string $id, string $type, Generation $generation, string $status, ?string $pixelforgeId = null): array
    {
        return ['id' => $id, 'object' => 'event', 'type' => $type, 'created_at' => now()->toIso8601String(),
            'data' => ['object' => $this->remote($generation, $status, $pixelforgeId)]];
    }

    private function sendWebhook(array $event)
    {
        $body = json_encode($event);
        $t = time();
        $sig = hash_hmac('sha256', "{$t}.{$body}", self::SECRET);

        return $this->call('POST', '/webhooks/pixelforge', [], [], [],
            ['HTTP_Pixelforge-Signature' => "t={$t},v1={$sig}", 'HTTP_Pixelforge-Event-Id' => $event['id'], 'CONTENT_TYPE' => 'application/json'], $body);
    }

    private function pricing(): array
    {
        return [
            'object' => 'pricing', 'currency' => 'usd', 'unit' => 'per_1m_tokens', 'rates' => self::RATES,
            'tokens' => [
                'characters_per_text_token' => 4, 'text_token_variance' => 0.15, 'per_reference_image' => 765,
                'output' => [
                    'low' => ['1024x1024' => 280, '1536x1024' => 420, '1024x1536' => 420],
                    'medium' => ['1024x1024' => 1100, '1536x1024' => 1650, '1024x1536' => 1650],
                    'high' => ['1024x1024' => 4300, '1536x1024' => 6450, '1024x1536' => 6450],
                ],
                'reasoning' => ['low' => ['min' => 0, 'max' => 500], 'medium' => ['min' => 200, 'max' => 2000], 'high' => ['min' => 1000, 'max' => 8000]],
            ],
        ];
    }
}
