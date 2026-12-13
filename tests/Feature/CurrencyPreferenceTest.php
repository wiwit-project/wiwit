<?php

use App\Enums\CurrencyDisplay;
use App\Livewire\Profile\CurrencySettings;
use App\Models\Currency;
use App\Models\Transaction;
use App\Models\User;
use App\Support\CurrencyFormatter;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.currency' => null]);

    // A slice of the synced Frankfurter list, including currencies that share symbols ($, ¥).
    collect([
        'AUD' => '$', 'CNY' => '¥', 'EUR' => '€', 'HKD' => '$', 'IDR' => 'Rp',
        'JPY' => '¥', 'MYR' => 'RM', 'SGD' => '$', 'THB' => '฿', 'USD' => '$',
    ])->each(fn (string $symbol, string $isoCode) => Currency::factory()->create([
        'iso_code' => $isoCode,
        'symbol' => $symbol,
    ]));
});

it('falls back to MYR when no currency is configured', function () {
    $user = User::factory()->create();

    expect($user->baseCurrency())->toBe('MYR');
});

it('uses the user preference when APP_CURRENCY is not set', function () {
    $user = User::factory()->create(['currency' => 'JPY']);

    expect($user->baseCurrency())->toBe('JPY');
});

it('lets APP_CURRENCY override the user preference', function () {
    config(['app.currency' => 'USD']);
    $user = User::factory()->create(['currency' => 'JPY']);

    expect($user->baseCurrency())->toBe('USD')
        ->and($user->canChangeBaseCurrency())->toBeFalse();
});

it('locks the base currency once the user has any transaction, including trashed ones', function () {
    $user = User::factory()->create();
    expect($user->canChangeBaseCurrency())->toBeTrue();

    Transaction::factory()->create(['user_id' => $user->id])->delete();

    expect($user->canChangeBaseCurrency())->toBeFalse();
});

it('does not lock other users when one user has transactions', function () {
    Transaction::factory()->create();

    expect(User::factory()->create()->canChangeBaseCurrency())->toBeTrue();
});

it('shows the currency section on the profile page', function () {
    $this->actingAs(User::factory()->create())
        ->get('/dashboard/profile')
        ->assertOk()
        ->assertSeeLivewire(CurrencySettings::class)
        ->assertSee('Base currency');
});

it('saves the base currency from the profile page', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test(CurrencySettings::class)
        ->assertSet('data.currency', 'MYR')
        ->set('data.currency', 'SGD')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertNotified();

    expect($user->fresh()->currency)->toBe('SGD');
});

it('rejects currencies without exchange rates', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test(CurrencySettings::class)
        ->set('data.currency', 'XYZ')
        ->call('submit')
        ->assertHasErrors(['data.currency']);

    expect($user->fresh()->currency)->toBeNull();
});

it('does not change the base currency once transactions exist', function () {
    $user = User::factory()->create(['currency' => 'MYR']);
    Transaction::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    Livewire::test(CurrencySettings::class)
        ->assertFormFieldDisabled('currency')
        ->set('data.currency', 'JPY')
        ->call('submit');

    expect($user->fresh()->currency)->toBe('MYR');
});

it('disables the currency field when APP_CURRENCY is set', function () {
    config(['app.currency' => 'USD']);
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test(CurrencySettings::class)
        ->assertSet('data.currency', 'USD')
        ->assertFormFieldDisabled('currency')
        ->assertSee('Set by the server (APP_CURRENCY)')
        ->set('data.currency', 'JPY')
        ->call('submit');

    expect($user->fresh()->currency)->toBeNull();
});

it('exposes the base currency in the profile and transaction API', function () {
    $user = User::factory()->create(['currency' => 'THB']);
    Transaction::factory()->create(['user_id' => $user->id]);
    Sanctum::actingAs($user, ['view']);

    $this->getJson('/api/v1/profile')
        ->assertOk()
        ->assertJsonPath('currency', 'THB');

    $this->getJson('/api/v1/transactions')
        ->assertOk()
        ->assertJsonPath('data.0.currency', 'THB');
});

it('picks an unambiguous symbol for each currency', function (string $currency, string $symbol) {
    expect(CurrencyFormatter::label($currency))->toBe($symbol)
        ->and(CurrencyFormatter::label($currency, CurrencyDisplay::Code))->toBe($currency);
})->with([
    ['MYR', 'RM'],
    ['THB', '฿'],
    ['IDR', 'Rp'],
    ['EUR', '€'],
    ['USD', 'USD'],
    ['SGD', 'SGD'],
    ['AUD', 'AUD'],
    ['HKD', 'HKD'],
    ['JPY', 'JPY'],
    ['CNY', 'CNY'],
]);

it('falls back to the code when a currency has no symbol', function () {
    Currency::factory()->create(['iso_code' => 'CMD', 'symbol' => null]);

    expect(CurrencyFormatter::label('CMD'))->toBe('CMD');
});

it('formats amounts with the currency, sign and display preference', function () {
    expect(CurrencyFormatter::formatSigned('12.50', 'MYR', isPositive: false))->toBe("-RM\u{00A0}12.50")
        ->and(CurrencyFormatter::formatSigned('12.50', 'MYR', isPositive: true, display: CurrencyDisplay::Code))->toBe("+MYR\u{00A0}12.50")
        ->and(CurrencyFormatter::format(1500, 'JPY'))->toBe("JPY\u{00A0}1,500")
        ->and(CurrencyFormatter::format(1500, 'THB'))->toBe('฿1,500.00')
        ->and(CurrencyFormatter::format(1500, 'USD', CurrencyDisplay::Code))->toBe("USD\u{00A0}1,500.00");
});

it('formats money using the user preference', function () {
    $user = User::factory()->create(['currency' => 'MYR', 'currency_display' => CurrencyDisplay::Code]);

    expect($user->formatMoney(10))->toBe("MYR\u{00A0}10.00")
        ->and($user->currencyLabel())->toBe('MYR');

    $user->currency_display = CurrencyDisplay::Symbol;

    expect($user->formatMoney(10))->toBe("RM\u{00A0}10.00");
});

it('defaults new users to the symbol display', function () {
    expect(User::factory()->create()->fresh()->currencyDisplay())->toBe(CurrencyDisplay::Symbol);
});

it('changes the currency display even when the base currency is locked', function () {
    $user = User::factory()->create(['currency' => 'MYR']);
    Transaction::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    Livewire::test(CurrencySettings::class)
        ->assertSet('data.currency_display', CurrencyDisplay::Symbol->value)
        ->set('data.currency_display', CurrencyDisplay::Code->value)
        ->call('submit')
        ->assertHasNoErrors()
        ->assertNotified();

    expect($user->fresh())
        ->currency_display->toBe(CurrencyDisplay::Code)
        ->currency->toBe('MYR');
});
