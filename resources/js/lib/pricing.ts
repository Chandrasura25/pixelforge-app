// Mirrors app/Services/Pixelforge/CostCalculator.php so the price shows while typing.
// The server recomputes it on submit; this is only for display. BigInt keeps it exact.

export interface Pricing {
    rates: Record<TokenType, string>;
    tokens: {
        characters_per_text_token: number;
        text_token_variance: number;
        per_reference_image: number;
        output: Record<string, Record<string, number>>;
        reasoning: Record<string, { min: number; max: number }>;
    };
}

type TokenType = 'input_text_tokens' | 'input_image_tokens' | 'output_tokens' | 'reasoning_tokens';

const NANOS = 1_000_000_000n;

function toNanos(dollars: string): bigint {
    const [whole, fraction = ''] = dollars.split('.');
    return BigInt(whole) * NANOS + BigInt((fraction + '000000000').slice(0, 9));
}

const ceilDiv = (a: bigint, b: bigint) => (a + b - 1n) / b;

function providerCost(tokens: Record<TokenType, number>, rates: Record<TokenType, string>): bigint {
    return (Object.keys(tokens) as TokenType[]).reduce(
        (sum, type) => sum + ceilDiv(BigInt(tokens[type]) * toNanos(rates[type]), 1_000_000n),
        0n,
    );
}

export function estimate(pricing: Pricing, markupBps: number, prompt: string, size: string, quality: string, references: number) {
    const t = pricing.tokens;
    const text = Math.ceil([...prompt].length / t.characters_per_text_token);
    const common = {
        input_image_tokens: references * t.per_reference_image,
        output_tokens: t.output[quality][size],
    };
    const charge = (n: bigint) => ceilDiv(n * BigInt(10_000 + markupBps), 10_000n);
    const min = charge(providerCost({ ...common, input_text_tokens: Math.floor(text * (1 - t.text_token_variance)), reasoning_tokens: t.reasoning[quality].min }, pricing.rates));
    const max = charge(providerCost({ ...common, input_text_tokens: Math.ceil(text * (1 + t.text_token_variance)), reasoning_tokens: t.reasoning[quality].max }, pricing.rates));
    return { min: format(min), max: format(max) };
}

export function format(nanos: bigint): string {
    const whole = nanos / NANOS;
    let fraction = (nanos % NANOS).toString().padStart(9, '0').replace(/0+$/, '');
    fraction = fraction.padEnd(2, '0');
    return `$${whole}.${fraction}`;
}
