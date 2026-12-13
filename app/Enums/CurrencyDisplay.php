<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;

/**
 * How a currency is shown next to an amount.
 */
enum CurrencyDisplay: string implements HasLabel
{
    /**
     * Symbol such as "RM" or "$", falling back to an unambiguous form when symbols are shared.
     */
    case Symbol = 'symbol';

    /**
     * ISO 4217 code such as "MYR" or "USD".
     */
    case Code = 'code';

    public function getLabel(): string|Htmlable|null
    {
        return match ($this) {
            self::Symbol => 'Symbol (RM 12.30)',
            self::Code => 'Code (MYR 12.30)',
        };
    }
}
