<?php

namespace App\Livewire\Profile;

use App\Enums\CurrencyDisplay;
use App\Models\Currency;
use App\Models\User;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Jeffgreco13\FilamentBreezy\Livewire\MyProfileComponent;

class CurrencySettings extends MyProfileComponent
{
    protected string $view = 'livewire.profile.currency-settings';

    public static $sort = 15;

    /**
     * @var array{currency?: string|null}
     */
    public ?array $data = [];

    public static function getProfileComponentName(): string
    {
        return 'currency_settings';
    }

    /**
     * Breezy's base implementation returns a Stringable, which breaks Livewire snapshots.
     */
    public function getName(): string
    {
        return static::getProfileComponentName();
    }

    public function mount(): void
    {
        $this->form->fill([
            'currency' => $this->user()->baseCurrency(),
            'currency_display' => $this->user()->currencyDisplay(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('currency')
                    ->label('Base currency')
                    ->options(Currency::options())
                    ->searchable()
                    ->required()
                    ->exists(Currency::class, 'iso_code')
                    ->disabled(fn (): bool => ! $this->user()->canChangeBaseCurrency())
                    ->helperText(fn (): string => $this->lockReason()),
                Radio::make('currency_display')
                    ->label('Show amounts as')
                    ->options(CurrencyDisplay::class)
                    ->required()
                    ->helperText('Display only. Can be changed at any time.'),
            ])
            ->statePath('data');
    }

    public function submit(): void
    {
        $user = $this->user();
        $state = $this->form->getState();

        $user->forceFill(['currency_display' => $state['currency_display']]);

        // Disabled fields are not dehydrated, so "currency" is only present while it can still change.
        if ($user->canChangeBaseCurrency() && isset($state['currency'])) {
            $user->forceFill(['currency' => $state['currency']]);
        }

        $user->save();

        Notification::make()
            ->success()
            ->title('Currency settings updated')
            ->send();
    }

    private function lockReason(): string
    {
        if (config('app.currency') !== null) {
            return 'Set by the server (APP_CURRENCY) and applies to all users.';
        }

        if (! $this->user()->canChangeBaseCurrency()) {
            return 'Locked because you already have transactions recorded in this currency.';
        }

        return 'All amounts are recorded in this currency. It is locked after your first transaction.';
    }

    private function user(): User
    {
        /** @var User */
        return filament()->auth()->user();
    }
}
