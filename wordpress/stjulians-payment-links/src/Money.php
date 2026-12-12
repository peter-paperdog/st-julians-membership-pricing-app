<?php

namespace StJulians\PaymentLinks;

/**
 * GBP amounts are handled as integer pence everywhere. Floats are never used.
 */
final class Money
{
    public const MIN_PENCE = 100;          // £1.00
    public const DEFAULT_MAX_PENCE = 1000000; // £10,000.00

    /**
     * Parses what a member of staff typed ("1125", "1,125.00", "£925.5") into pence.
     * Returns null when the text is not an unambiguous GBP amount.
     */
    public static function parseToPence(string $input): ?int
    {
        $value = trim($input);
        $value = preg_replace('/^£\s*/u', '', $value);
        if ($value === null || $value === '') {
            return null;
        }
        // Either plain digits or digits grouped in thousands with commas; at most 2 decimals.
        if (!preg_match('/^(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.(\d{1,2}))?$/', $value, $m)) {
            return null;
        }
        [$pounds] = explode('.', str_replace(',', '', $value), 2);
        $pence = isset($m[1]) ? str_pad($m[1], 2, '0') : '00';
        if (strlen(ltrim($pounds, '0')) > 7) {
            return null;
        }
        return ((int) $pounds) * 100 + (int) $pence;
    }

    public static function format(int $pence): string
    {
        $sign = $pence < 0 ? '-' : '';
        $pence = abs($pence);
        return $sign . '£' . number_format(intdiv($pence, 100)) . '.' . str_pad((string) ($pence % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function maxPence(): int
    {
        $max = defined('STJ_PAYLINKS_MAX_PENCE') ? (int) STJ_PAYLINKS_MAX_PENCE : self::DEFAULT_MAX_PENCE;
        return (int) apply_filters('stj_paylinks_max_pence', $max);
    }
}
