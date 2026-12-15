<?php

use App\Filament\Resources\Transactions\Pages\EditTransaction;
use App\Filament\Resources\Transactions\Pages\ManageTransactions;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\Transaction;
use App\Models\User;
use App\Support\ExchangeRates;
use Filament\Actions\CreateAction;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.currency' => null]);

    collect(['MYR' => 'RM', 'JPY' => '¥', 'USD' => '$', 'SGD' => '$'])
        ->each(fn (string $symbol, string $isoCode) => Currency::factory()->create([
            'iso_code' => $isoCode,
            'symbol' => $symbol,
        ]));

    $this->user = User::factory()->create(['currency' => 'MYR']);
});

/**
 * Fake Frankfurter returning the given rate for every rates request.
 */
function fakeFrankfurterRate(?float $rate): void
{
    Http::fake([
        '*/rates*' => function (Request $request) use ($rate) {
            if ($rate === null) {
                return Http::response([]);
            }

            return Http::response([[
                'date' => $request->data()['date'] ?? today()->toDateString(),
                'base' => $request->data()['base'],
                'quote' => $request->data()['quotes'],
                'rate' => $rate,
            ]]);
        },
    ]);
}

describe('exchange rates', function () {
    it('fetches a historical rate once and caches it', function () {
        fakeFrankfurterRate(0.025806);
        $rates = app(ExchangeRates::class);

        expect($rates->rate('JPY', 'MYR', Carbon::parse('2026-12-01')))->toBe('0.025806')
            ->and($rates->rate('JPY', 'MYR', Carbon::parse('2026-12-01')))->toBe('0.025806000000');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'date=2026-12-01'));
        expect(ExchangeRate::count())->toBe(1);
    });

    it('asks for the latest rate for today and future dates', function () {
        fakeFrankfurterRate(4.4);

        expect(app(ExchangeRates::class)->rate('USD', 'MYR', today()->addWeek()))->toBe('4.4');

        Http::assertSent(fn (Request $request): bool => ! array_key_exists('date', $request->data()));
        expect(ExchangeRate::sole()->date->toDateString())->toBe(today()->toDateString());
    });

    it('returns 1 for the same currency without calling Frankfurter', function () {
        Http::fake();

        expect(app(ExchangeRates::class)->rate('MYR', 'MYR', today()))->toBe('1');

        Http::assertNothingSent();
    });

    it('returns null when Frankfurter has no rate or fails', function () {
        fakeFrankfurterRate(null);
        expect(app(ExchangeRates::class)->rate('JPY', 'MYR', today()))->toBeNull();

        Http::fake(['*' => Http::response(status: 500)]);
        expect(app(ExchangeRates::class)->rate('USD', 'MYR', today()))->toBeNull()
            ->and(ExchangeRate::count())->toBe(0);
    });
});

describe('api', function () {
    beforeEach(function () {
        Sanctum::actingAs($this->user, ['view', 'create', 'update']);
    });

    it('calculates the base amount from the looked up rate', function () {
        fakeFrankfurterRate(0.025806);

        $this->postJson('/api/v1/transactions', [
            'type' => 'expense',
            'original_currency' => 'JPY',
            'original_amount' => 1500,
            'transaction_date' => '2026-12-01',
        ])->assertCreated()
            ->assertJsonPath('amount', '38.71')
            ->assertJsonPath('currency', 'MYR')
            ->assertJsonPath('original_currency', 'JPY')
            ->assertJsonPath('original_amount', '1500.0000')
            ->assertJsonPath('exchange_rate', '0.025806000000');
    });

    it('derives the rate when the base amount is given', function () {
        Http::fake();

        $this->postJson('/api/v1/transactions', [
            'type' => 'expense',
            'amount' => '40.00',
            'original_currency' => 'JPY',
            'original_amount' => 1600,
            'transaction_date' => '2026-12-01',
        ])->assertCreated()
            ->assertJsonPath('amount', '40.00')
            ->assertJsonPath('exchange_rate', '0.025000000000');

        Http::assertNothingSent();
    });

    it('calculates the base amount from a given rate', function () {
        Http::fake();

        $this->postJson('/api/v1/transactions', [
            'type' => 'expense',
            'original_currency' => 'USD',
            'original_amount' => '10.50',
            'exchange_rate' => '4.5',
            'transaction_date' => '2026-12-01',
        ])->assertCreated()
            ->assertJsonPath('amount', '47.25');

        Http::assertNothingSent();
    });

    it('asks for the rate or base amount when no rate is available', function () {
        fakeFrankfurterRate(null);

        $this->postJson('/api/v1/transactions', [
            'type' => 'expense',
            'original_currency' => 'JPY',
            'original_amount' => 1500,
            'transaction_date' => '2026-12-01',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['exchange_rate']);

        expect(Transaction::count())->toBe(0);
    });

    it('validates the foreign currency fields', function () {
        $this->postJson('/api/v1/transactions', [
            'type' => 'expense',
            'original_currency' => 'XYZ',
            'transaction_date' => '2026-12-01',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['original_currency']);

        $this->postJson('/api/v1/transactions', [
            'type' => 'expense',
            'original_currency' => 'JPY',
            'transaction_date' => '2026-12-01',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['original_amount']);

        $this->postJson('/api/v1/transactions', [
            'type' => 'expense',
            'transaction_date' => '2026-12-01',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['amount']);
    });

    it('treats the base currency as a normal transaction', function () {
        $this->postJson('/api/v1/transactions', [
            'type' => 'expense',
            'amount' => '12.30',
            'original_currency' => 'MYR',
            'original_amount' => 99,
            'transaction_date' => '2026-12-01',
        ])->assertCreated()
            ->assertJsonPath('amount', '12.30')
            ->assertJsonPath('original_currency', null)
            ->assertJsonPath('original_amount', null)
            ->assertJsonPath('exchange_rate', null);
    });

    it('keeps the recorded rate when only the original amount changes', function () {
        Http::fake();
        $transaction = Transaction::factory()->for($this->user)->create([
            'amount' => '25.00',
            'original_currency' => 'JPY',
            'original_amount' => 1000,
            'exchange_rate' => '0.025',
        ]);

        $this->patchJson("/api/v1/transactions/{$transaction->id}", ['original_amount' => 2000])
            ->assertOk()
            ->assertJsonPath('amount', '50.00')
            ->assertJsonPath('exchange_rate', '0.025000000000');

        Http::assertNothingSent();
    });

    it('updates the rate when the base amount changes', function () {
        $transaction = Transaction::factory()->for($this->user)->create([
            'amount' => '25.00',
            'original_currency' => 'JPY',
            'original_amount' => 1000,
            'exchange_rate' => '0.025',
        ]);

        $this->patchJson("/api/v1/transactions/{$transaction->id}", ['amount' => '27.00'])
            ->assertOk()
            ->assertJsonPath('amount', '27.00')
            ->assertJsonPath('exchange_rate', '0.027000000000');
    });

    it('leaves money fields alone when other fields change', function () {
        Http::fake();
        $transaction = Transaction::factory()->for($this->user)->create([
            'amount' => '25.00',
            'original_currency' => 'JPY',
            'original_amount' => 1000,
            'exchange_rate' => '0.025',
        ]);

        $this->patchJson("/api/v1/transactions/{$transaction->id}", ['notes' => 'Ramen', 'transaction_date' => '2026-11-01'])
            ->assertOk()
            ->assertJsonPath('amount', '25.00')
            ->assertJsonPath('exchange_rate', '0.025000000000');

        Http::assertNothingSent();
    });

    it('removes the foreign currency details when switching back to the base currency', function () {
        $transaction = Transaction::factory()->for($this->user)->create([
            'amount' => '25.00',
            'original_currency' => 'JPY',
            'original_amount' => 1000,
            'exchange_rate' => '0.025',
        ]);

        $this->patchJson("/api/v1/transactions/{$transaction->id}", ['original_currency' => null])
            ->assertOk()
            ->assertJsonPath('amount', '25.00')
            ->assertJsonPath('original_currency', null)
            ->assertJsonPath('original_amount', null);
    });
});

describe('filament', function () {
    beforeEach(function () {
        $this->actingAs($this->user);
    });

    it('fills in the rate and base amount while typing', function () {
        fakeFrankfurterRate(0.025806);

        Livewire::test(ManageTransactions::class)
            ->mountAction(CreateAction::class)
            ->fillForm([
                'transaction_date' => '2026-12-01',
                'original_amount' => '1500',
                'original_currency' => 'JPY',
            ])
            ->assertSchemaStateSet([
                'exchange_rate' => '0.025806',
                'amount' => '38.71',
            ], 'mountedActionSchema0');
    });

    it('creates a foreign currency transaction with the amount from the bank statement', function () {
        Http::fake();

        Livewire::test(ManageTransactions::class)
            ->callAction(CreateAction::class, [
                'title' => 'Ramen',
                'type' => 'expense',
                'original_currency' => 'JPY',
                'original_amount' => '1500',
                'exchange_rate' => '0.025',
                'amount' => '40.00',
                'transaction_date' => '2026-12-01',
            ])
            ->assertHasNoFormErrors();

        expect(Transaction::sole())
            ->amount->toBe('40.00')
            ->original_currency->toBe('JPY')
            ->original_amount->toBe('1500.0000')
            // 1500 x 0.025 = 37.50, but the bank charged 40.00, so the rate follows the amount
            ->exchange_rate->toBe('0.026666666667');
    });

    it('stores base currency transactions without foreign details', function () {
        Livewire::test(ManageTransactions::class)
            ->callAction(CreateAction::class, [
                'title' => 'Lunch',
                'type' => 'expense',
                'amount' => '12.30',
                'transaction_date' => '2026-12-01',
            ])
            ->assertHasNoFormErrors();

        expect(Transaction::sole())
            ->amount->toBe('12.30')
            ->original_currency->toBeNull()
            ->exchange_rate->toBeNull();
    });

    it('shows the original amount under the base amount', function () {
        Transaction::factory()->for($this->user)->expense()->create([
            'amount' => '45.00',
            'original_currency' => 'USD',
            'original_amount' => 10,
            'exchange_rate' => '4.5',
            'transaction_date' => today(),
        ]);

        Livewire::test(ManageTransactions::class)
            ->assertSee("-RM\u{00A0}45.00")
            ->assertSee('$10.00 USD')
            ->assertSee('1 USD = 4.5 MYR');
    });

    it('clears the foreign details when editing back to the base currency', function () {
        $transaction = Transaction::factory()->for($this->user)->create([
            'amount' => '25.00',
            'original_currency' => 'JPY',
            'original_amount' => 1000,
            'exchange_rate' => '0.025',
        ]);

        Livewire::test(EditTransaction::class, ['record' => $transaction->id])
            ->assertSchemaStateSet(['original_currency' => 'JPY'])
            ->fillForm(['original_currency' => 'MYR'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($transaction->fresh())
            ->amount->toBe('25.00')
            ->original_currency->toBeNull()
            ->original_amount->toBeNull()
            ->exchange_rate->toBeNull();
    });
});
