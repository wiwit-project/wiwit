<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Predefined date ranges for filtering options.
 */
enum DateRange: string implements HasLabel
{
    case Today = 'today';

    case Yesterday = 'yesterday';

    case Last7Days = 'last_7_days';

    case Last30Days = 'last_30_days';

    case Last90Days = 'last_90_days';

    case LastYear = 'last_year';

    case Custom = 'custom';

    public function getLabel(): string
    {
        return match ($this) {
            self::Today => 'Today',
            self::Yesterday => 'Yesterday',
            self::Last7Days => 'Last 7 days',
            self::Last30Days => 'Last 30 days',
            self::Last90Days => 'Last 90 days',
            self::LastYear => 'Last 1 year',
            self::Custom => 'Custom',
        };
    }

    public function dates(): ?array
    {
        return match ($this) {
            self::Today => [today(), today()],
            self::Yesterday => [today()->subDay(), today()->subDay()],
            self::Last7Days => [today()->subDays(6), today()],
            self::Last30Days => [today()->subDays(29), today()],
            self::Last90Days => [today()->subDays(89), today()],
            self::LastYear => [today()->subYear()->addDay(), today()],
            self::Custom => null,
        };
    }
}
