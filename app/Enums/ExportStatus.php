<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The lifecycle states of a transaction export.
 */
enum ExportStatus: string implements HasLabel
{
    case Queued = 'queued';

    case Processing = 'processing';

    case Completed = 'completed';

    case Failed = 'failed';

    case Expired = 'expired';

    public function getLabel(): string
    {
        return match ($this) {
            self::Queued => 'Queued',
            self::Processing => 'Processing',
            self::Completed => 'Completed',
            self::Failed => 'Failed',
            self::Expired => 'Expired',
        };
    }

    public function isPending(): bool
    {
        return match ($this) {
            self::Queued, self::Processing => true,
            default => false,
        };
    }
}
