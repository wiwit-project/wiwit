<?php

namespace App\Support;

use App\Enums\CurrencyDisplay;
use App\Models\Currency;
use NumberFormatter;

class CurrencyFormatter
{
    /**
     * Label shown next to amounts, e.g. "RM" (symbol) or "MYR" (code).
     */
    public static function label(string $currency, CurrencyDisplay $display = CurrencyDisplay::Symbol): string
    {
        if ($display === CurrencyDisplay::Code) {
            return $currency;
        }

        $symbols = self::symbols();
        $symbol = $symbols[$currency] ?? null;

        if ($symbol === null || count(array_keys($symbols, $symbol, true)) > 1) {
            return $currency;
        }

        return $symbol;
    }

    /**
     * Format an amount in the given currency, e.g. "RM 12.50" or "MYR 12.50".
     */
    public static function format(float|string $amount, string $currency, CurrencyDisplay $display = CurrencyDisplay::Symbol): string
    {
        $formatter = new NumberFormatter(app()->getLocale(), NumberFormatter::CURRENCY);
        $formatter->setTextAttribute(NumberFormatter::CURRENCY_CODE, $currency);
        $formatter->setSymbol(NumberFormatter::CURRENCY_SYMBOL, self::label($currency, $display));

        return $formatter->format((float) $amount);
    }

    /**
     * Format an absolute amount prefixed with "+" or "-".
     */
    public static function formatSigned(float|string $amount, string $currency, bool $isPositive, CurrencyDisplay $display = CurrencyDisplay::Symbol): string
    {
        return ($isPositive ? '+' : '-').self::format(abs((float) $amount), $currency, $display);
    }

    /**
     * Symbols of the synced currencies, e.g. ['MYR' => 'RM', 'SGD' => '$'], loaded once per request.
     *
     * @return array<string, string|null>
     */
    private static function symbols(): array
    {
        return once(fn (): array => Currency::query()->pluck('symbol', 'iso_code')->all());
    }
}
