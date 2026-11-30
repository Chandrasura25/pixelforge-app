<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Money is kept as integer nanodollars (1 USD = 1,000,000,000 nanodollars).
 *
 * Pixelforge reports costs as exact decimal strings with nine decimal places, so a nanodollar is
 * the smallest unit we ever need to store, and integers never drift the way floats do.
 */
final class Money
{
    public const NANOS_PER_DOLLAR = 1_000_000_000;

    /** "0.046125000" -> 46125000. Accepts up to nine decimal places; rejects anything else. */
    public static function toNanos(string $dollars): int
    {
        $dollars = trim($dollars);
        if (! preg_match('/^(\d+)(?:\.(\d{1,9}))?$/', $dollars, $m)) {
            throw new InvalidArgumentException("Not a dollar amount: {$dollars}");
        }

        return (int) $m[1] * self::NANOS_PER_DOLLAR + (int) str_pad($m[2] ?? '', 9, '0');
    }

    /** 46125000 -> "0.046125000" (exact, nine decimals, same shape Pixelforge uses). */
    public static function toDecimal(int $nanos): string
    {
        $sign = $nanos < 0 ? '-' : '';
        $nanos = abs($nanos);

        return $sign.intdiv($nanos, self::NANOS_PER_DOLLAR).'.'.str_pad((string) ($nanos % self::NANOS_PER_DOLLAR), 9, '0', STR_PAD_LEFT);
    }

    /** For display: "$0.046125". Trailing zeros trimmed, at least two decimals. */
    public static function format(int $nanos): string
    {
        $decimal = rtrim(self::toDecimal(abs($nanos)), '0');
        [$whole, $fraction] = explode('.', $decimal);
        $fraction = str_pad($fraction, 2, '0');

        return ($nanos < 0 ? '-' : '').'$'.$whole.'.'.$fraction;
    }

    /**
     * Rates are dollars per 1M tokens, e.g. "12.50". The exact cost of `$tokens` at that rate,
     * in nanodollars. tokens x rate(nanodollars per 1M) / 1M. Rounded up only if a rate ever has
     * more than three decimals (it can't produce a fraction of a nanodollar otherwise).
     */
    public static function tokenCostNanos(int $tokens, string $ratePerMillion): int
    {
        $rateNanosPerMillion = self::toNanos($ratePerMillion);

        return self::ceilDiv($tokens * $rateNanosPerMillion, 1_000_000);
    }

    /** What the user pays: provider cost plus markup, rounded up to the next nanodollar. */
    public static function withMarkup(int $providerNanos, int $markupBps): int
    {
        return self::ceilDiv($providerNanos * (10_000 + $markupBps), 10_000);
    }

    private static function ceilDiv(int $a, int $b): int
    {
        return intdiv($a + $b - 1, $b);
    }
}
