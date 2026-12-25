<?php

declare(strict_types=1);

namespace Liebreich\XRechnung;

/**
 * Exact 64-bit integer-cent arithmetic with zero IEEE-754 floating-point drift.
 */
final class MoneyMath
{
    /**
     * Parse a strict EN 16931 decimal string (dot separator) into exact integer cents.
     * Half-up rounding is applied when more than 2 fractional digits are supplied.
     */
    public static function parseCents(string $raw): ?int
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (!preg_match('/^([+-]?)(\d{1,14})(?:\.(\d{1,8}))?$/', $trimmed, $m)) {
            return null;
        }

        $negative = $m[1] === '-';
        $wholeStr = ltrim($m[2], '0');
        if ($wholeStr === '') {
            $wholeStr = '0';
        }
        if (strlen($wholeStr) > 14) {
            return null;
        }

        $whole = (int) $wholeStr;
        $fracRaw = $m[3] ?? '';
        $fracPadded = str_pad(substr($fracRaw, 0, 2), 2, '0', STR_PAD_RIGHT);
        $cents = ($whole * 100) + (int) $fracPadded;

        if (strlen($fracRaw) > 2 && ((int) $fracRaw[2]) >= 5) {
            $cents += 1;
        }

        return $negative ? -$cents : $cents;
    }

    /**
     * Parse a decimal percentage (e.g. "19", "19.00", "7.7", "0") into integer basis points (1% = 10000 micro-percent).
     * Returns micro-percent scaled by 10_000 (so 19.00% = 190000, 7.75% = 77500).
     */
    public static function parseRateScaled(string $raw): ?int
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (!preg_match('/^([+-]?)(\d{1,3})(?:\.(\d{1,4}))?$/', $trimmed, $m)) {
            return null;
        }
        if ($m[1] === '-') {
            return null;
        }
        $whole = (int) $m[2];
        $frac = str_pad($m[3] ?? '', 4, '0', STR_PAD_RIGHT);
        return ($whole * 10000) + (int) $frac;
    }

    /**
     * Compute exact expected VAT amount in cents: round_half_up(taxableCents * rateScaled / 1_000_000).
     */
    public static function computeVatCents(int $taxableCents, int $rateScaled): int
    {
        $negative = $taxableCents < 0;
        $absTaxable = $negative ? -$taxableCents : $taxableCents;
        $denom = 1000000;
        $q = intdiv($absTaxable, $denom);
        $r = $absTaxable % $denom;
        $prodHigh = $q * $rateScaled;
        $prodLow = ($r * $rateScaled) + 500000;
        $result = $prodHigh + intdiv($prodLow, $denom);
        return $negative ? -$result : $result;
    }

    public static function formatCents(?int $cents): string
    {
        if ($cents === null) {
            return 'n/a';
        }
        $negative = $cents < 0;
        $abs = $negative ? -$cents : $cents;
        $whole = intdiv($abs, 100);
        $frac = str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
        return ($negative ? '-' : '') . $whole . '.' . $frac;
    }
}
