<?php

namespace App\Support;

use App\Models\ExchangeRate;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Daily exchange rates from Frankfurter, cached in the exchange_rates table.
 */
class ExchangeRates
{
    /**
     * Get foreign currency rate on a given $date, e.g. JPY -> MYR = "0.025806".
     * Future dates use the latest rate. Returns null when no rate is available.
     */
    public function rate(string $base, string $quote, CarbonInterface $date): ?string
    {
        if ($base === $quote) {
            return '1';
        }

        $date = Carbon::parse($date)->min(today())->startOfDay();

        $cached = ExchangeRate::query()
            ->whereDate('date', $date)
            ->where('base', $base)
            ->where('quote', $quote)
            ->value('rate');

        if ($cached !== null) {
            return (string) $cached;
        }

        $rate = $this->fetch($base, $quote, $date);

        if ($rate === null) {
            return null;
        }

        ExchangeRate::query()->upsert(
            [['date' => $date->toDateString(), 'base' => $base, 'quote' => $quote, 'rate' => $rate]],
            uniqueBy: ['date', 'base', 'quote'],
            update: ['rate'],
        );

        return $rate;
    }

    private function fetch(string $base, string $quote, CarbonInterface $date): ?string
    {
        $query = ['base' => $base, 'quotes' => $quote];

        // Today's rate may not be published yet, so ask for the latest one instead.
        if (! $date->isToday()) {
            $query['date'] = $date->toDateString();
        }

        try {
            $rate = Http::baseUrl(config('services.frankfurter.url'))
                ->acceptJson()
                ->timeout(5)
                ->get('rates', $query)
                ->throw()
                ->collect()
                ->firstWhere('quote', $quote)['rate'] ?? null;
        } catch (ConnectionException|RequestException $exception) {
            Log::warning('Unable to fetch exchange rate', [
                'base' => $base,
                'quote' => $quote,
                'date' => $date->toDateString(),
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        return $rate === null ? null : (string) $rate;
    }
}
