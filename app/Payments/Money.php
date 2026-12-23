<?php

namespace App\Payments;

use InvalidArgumentException;

/**
 * Money is kept as an integer count of the currency's minor unit (kobo, cents). These helpers are
 * the only places that convert to or from the "12,500.00" form that people and some APIs use.
 */
final class Money
{
    public static function format(int $minor, string $currency): string
    {
        return $currency.' '.number_format($minor / 100, 2);
    }

    /** 1250050 becomes "12500.50". For APIs that take major units, such as Flutterwave. */
    public static function toMajor(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * "12500.50", 12500.5 or 12500 becomes 1250050. A float is first fixed to two decimal places,
     * so a value such as 0.1 + 0.2 cannot turn into an off-by-one kobo.
     */
    public static function fromMajor(int|float|string $major): int
    {
        $text = is_string($major) ? trim($major) : number_format((float) $major, 2, '.', '');

        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $text, $parts)) {
            throw new InvalidArgumentException("[{$text}] is not an amount in major units.");
        }

        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }
}
