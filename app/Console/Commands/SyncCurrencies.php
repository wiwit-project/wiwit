<?php

namespace App\Console\Commands;

use App\Models\Currency;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

#[Signature('currencies:sync')]
#[Description('Sync the list of currencies with exchange rates from Frankfurter')]
class SyncCurrencies extends Command
{
    /**
     * Currencies whose latest rate is older than this are treated as retired.
     */
    private const int RETIRED_AFTER_DAYS = 30;

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        try {
            $currencies = $this->fetchActiveCurrencies();
        } catch (ConnectionException|RequestException $exception) {
            $this->components->error("Unable to fetch currencies, keeping the existing list: {$exception->getMessage()}");

            return self::FAILURE;
        }

        if ($currencies->isEmpty()) {
            $this->components->error('Frankfurter returned no currencies, keeping the existing list.');

            return self::FAILURE;
        }

        Currency::upsert(
            $currencies->all(),
            uniqueBy: ['iso_code'],
            update: ['iso_numeric', 'name', 'symbol', 'type', 'start_date', 'end_date'],
        );

        // Keep retired currencies that someone still uses as their base currency.
        $removed = Currency::query()
            ->whereNotIn('iso_code', $currencies->pluck('iso_code'))
            ->whereNotIn('iso_code', User::query()->whereNotNull('currency')->select('currency'))
            ->delete();

        $this->components->info("Synced {$currencies->count()} currencies, removed {$removed} retired.");

        return self::SUCCESS;
    }

    /**
     * Get active currencies from Frankfurter
     *
     * @return Collection<int, array{iso_code: string, iso_numeric: ?string, name: string, symbol: ?string, type: string, start_date: string, end_date: string}>
     */
    private function fetchActiveCurrencies(): Collection
    {
        $retiredBefore = Carbon::today()->subDays(self::RETIRED_AFTER_DAYS);

        return Http::baseUrl(config('services.frankfurter.url'))
            ->acceptJson()
            ->timeout(15)
            ->retry(2, 500)
            ->get('currencies')
            ->throw()
            ->collect()
            ->filter(fn (array $currency): bool => $currency['type'] === 'currency'
                && Carbon::parse($currency['end_date'])->gte($retiredBefore))
            ->map(fn (array $currency): array => Arr::only($currency, [
                'iso_code', 'iso_numeric', 'name', 'symbol', 'type', 'start_date', 'end_date',
            ]))
            ->values();
    }
}
