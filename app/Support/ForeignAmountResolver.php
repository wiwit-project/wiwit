<?php

namespace App\Support;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Keeps a transaction's base amount, original amount and exchange rate consistent.
 * For a foreign currency transaction, whichever values the user gave win.
 */
class ForeignAmountResolver
{
    public const array FIELDS = ['amount', 'original_currency', 'original_amount', 'exchange_rate'];

    public function __construct(private ExchangeRates $exchangeRates) {}

    /**
     * Returns the resolved money fields, or an empty array when an update changes none of them.
     *
     * @param  array<string, mixed>  $input  Validated input; on update only the changed fields
     * @return array{amount?: string, original_currency?: ?string, original_amount?: ?string, exchange_rate?: ?string}
     *
     * @throws ValidationException
     */
    public function resolve(User $user, array $input, ?Transaction $existing = null): array
    {
        if ($existing !== null && ! Arr::hasAny($input, self::FIELDS)) {
            return [];
        }

        $baseCurrency = $user->baseCurrency();
        $currency = array_key_exists('original_currency', $input)
            ? ($input['original_currency'] ?: null)
            : $existing?->original_currency;

        if ($currency === null || $currency === $baseCurrency) {
            if (blank($input['amount'] ?? $existing?->amount)) {
                throw ValidationException::withMessages(['amount' => 'The amount field is required.']);
            }

            return [
                'amount' => $this->money($input['amount'] ?? $existing?->amount),
                'original_currency' => null,
                'original_amount' => null,
                'exchange_rate' => null,
            ];
        }

        $originalAmount = $input['original_amount'] ?? $existing?->original_amount;

        if (blank($originalAmount)) {
            throw ValidationException::withMessages([
                'original_amount' => "Enter the amount paid in {$currency}.",
            ]);
        }

        $amount = filled($input['amount'] ?? null) ? $input['amount'] : null;
        $rate = $this->resolveRate($input, $existing, $currency, $baseCurrency, $originalAmount, $amount);

        if ($rate === null) {
            throw ValidationException::withMessages([
                'exchange_rate' => "No exchange rate is available for {$currency}. Enter the exchange rate or the amount in {$baseCurrency}.",
            ]);
        }

        return [
            'amount' => $this->money($amount ?? (float) $originalAmount * (float) $rate),
            'original_currency' => $currency,
            'original_amount' => (string) $originalAmount,
            'exchange_rate' => (string) $rate,
        ];
    }

    /**
     * Pick the exchange rate for a foreign currency transaction, first match wins.
     * Returns null when no rate is available.
     *
     * @param  array<string, mixed>  $input
     */
    private function resolveRate(array $input, ?Transaction $existing, string $currency, string $baseCurrency, float|int|string $originalAmount, float|int|string|null $amount): float|string|null
    {
        // 1. The user typed the rate themselves.
        if (filled($input['exchange_rate'] ?? null)) {
            return $input['exchange_rate'];
        }

        // 2. The user typed the base amount (e.g. from a bank statement), so derive the rate from it.
        if ($amount !== null && (float) $originalAmount > 0) {
            return round((float) $amount / (float) $originalAmount, 12);
        }

        // 3. Editing only the original amount keeps the rate the transaction was recorded with.
        $isSameCurrency = $existing?->original_currency === $currency;
        $dateChanged = array_key_exists('transaction_date', $input);

        if ($isSameCurrency && ! $dateChanged) {
            return $existing->exchange_rate;
        }

        // 4. Otherwise look up the rate on the transaction date.
        $date = Carbon::parse($input['transaction_date'] ?? $existing?->transaction_date ?? today());

        return $this->exchangeRates->rate($currency, $baseCurrency, $date);
    }

    private function money(float|int|string|null $value): string
    {
        return number_format(round((float) $value, 2), 2, '.', '');
    }
}
