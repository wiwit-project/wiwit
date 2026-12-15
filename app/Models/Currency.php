<?php

namespace App\Models;

use Database\Factories\CurrencyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Currencies with exchange rates available, synced from Frankfurter by `php artisan currencies:sync`.
 */
class Currency extends Model
{
    /** @use HasFactory<CurrencyFactory> */
    use HasFactory;

    /**
     * Currency used when neither APP_CURRENCY nor the user's preference is set.
     */
    public const string FALLBACK = 'MYR';

    protected $primaryKey = 'iso_code';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'iso_code',
        'iso_numeric',
        'name',
        'symbol',
        'type',
        'start_date',
        'end_date',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
        ];
    }

    public static function options(): array
    {
        return static::query()
            ->orderBy('iso_code')
            ->pluck('name', 'iso_code')
            ->map(fn (string $name, string $isoCode): string => "{$isoCode} - {$name}")
            ->all();
    }
}
