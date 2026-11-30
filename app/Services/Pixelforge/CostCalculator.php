<?php

namespace App\Services\Pixelforge;

use App\Support\Money;

/**
 * Works out what a generation costs. Pixelforge never returns a price, only token usage and the
 * rates the generation was billed at, so cost = sum(tokens x rate) for each kind of token.
 */
final class CostCalculator
{
    public const TOKEN_TYPES = ['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'];

    public function __construct(private readonly int $markupBps) {}

    /** Exact provider cost, in nanodollars, from a finished generation's usage and rates. */
    public function providerCost(array $usage, array $rates): int
    {
        $total = 0;
        foreach (self::TOKEN_TYPES as $type) {
            $total += Money::tokenCostNanos((int) ($usage[$type] ?? 0), (string) $rates[$type]);
        }

        return $total;
    }

    /** What the user is charged for a provider cost. */
    public function charge(int $providerNanos): int
    {
        return Money::withMarkup($providerNanos, $this->markupBps);
    }

    /**
     * The price range before submitting. Output and reference-image tokens are exact; prompt
     * tokens are ceil(chars / 4) +/- the published variance, and reasoning tokens fall within the
     * published range for the quality. Returns user prices (with markup) in nanodollars.
     *
     * @param  array  $pricing  the body of GET /v1/pricing
     * @return array{min:int, max:int}
     */
    public function estimate(array $pricing, string $prompt, string $size, string $quality, int $referenceImages): array
    {
        $tokens = $pricing['tokens'];
        $rates = $pricing['rates'];

        $textEstimate = (int) ceil(mb_strlen($prompt) / $tokens['characters_per_text_token']);
        $variance = (float) $tokens['text_token_variance'];
        $output = (int) $tokens['output'][$quality][$size];
        $images = $referenceImages * (int) $tokens['per_reference_image'];
        $reasoning = $tokens['reasoning'][$quality];

        $low = [
            'input_text_tokens' => (int) floor($textEstimate * (1 - $variance)),
            'input_image_tokens' => $images,
            'output_tokens' => $output,
            'reasoning_tokens' => (int) $reasoning['min'],
        ];
        $high = [
            'input_text_tokens' => (int) ceil($textEstimate * (1 + $variance)),
            'input_image_tokens' => $images,
            'output_tokens' => $output,
            'reasoning_tokens' => (int) $reasoning['max'],
        ];

        return [
            'min' => $this->charge($this->providerCost($low, $rates)),
            'max' => $this->charge($this->providerCost($high, $rates)),
        ];
    }
}
