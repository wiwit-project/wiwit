<?php

namespace App\Filament\Resources\Transactions;

use App\Enums\DateRange;
use App\Enums\TransactionType;
use App\Filament\Exports\TransactionExporter;
use App\Filament\Imports\TransactionImporter;
use App\Filament\Resources\Tags\TagResource;
use App\Filament\Resources\Transactions\Pages\EditTransaction;
use App\Filament\Resources\Transactions\Pages\ManageTransactions;
use App\Models\Category;
use App\Models\Tag;
use App\Models\Transaction;
use App\Support\TagBadge;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ImportAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Carbon;
use UnitEnum;

class TransactionResource extends Resource
{
    protected static ?string $model = Transaction::class;

    protected static string|UnitEnum|null $navigationGroup = 'Management';

    protected static ?int $navigationSort = 0;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Banknotes;

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('title')
                    ->maxLength(255),
                Select::make('type')
                    ->options(TransactionType::class)
                    ->default(TransactionType::Expense)
                    ->required(),
                TextInput::make('amount')
                    ->prefix(fn (): string => auth()->user()->currencyLabel())
                    ->required()
                    ->rules(['numeric', 'min:0'])
                    // To format the number to 2 decimal places when focus changes
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Set $set, ?string $state) {
                        if ($state === null || $state === '' || ! is_numeric($state)) {
                            return;
                        }

                        $set('amount', number_format((float) $state, 2, '.', ''));
                    }),
                Select::make('category_id')
                    ->relationship(
                        'category',
                        'name',
                        modifyQueryUsing: fn (Builder $query): Builder => $query
                            ->where('user_id', auth()->id())
                            ->where('is_active', true)
                            ->withCount([
                                'transactions' => fn (Builder $query): Builder => $query->where('user_id', auth()->id()),
                            ])
                            ->orderByDesc('transactions_count')
                            ->orderBy('name'),
                    )
                    ->searchable()
                    ->preload()
                    ->createOptionForm([
                        TextInput::make('name')
                            ->maxLength(255)
                            ->scopedUnique(
                                Category::class,
                                ignoreRecord: true,
                                modifyQueryUsing: fn (Builder $query): Builder => $query->where('user_id', auth()->id()),
                            )
                            ->required(),
                    ])
                    ->createOptionUsing(fn (array $data): int => Category::create([
                        ...$data,
                        'user_id' => auth()->id(),
                        'is_active' => true,
                    ])->getKey()),
                DatePicker::make('transaction_date')
                    ->required()
                    ->default(today()),
                Select::make('tags')
                    ->relationship(
                        'tags',
                        'name',
                        modifyQueryUsing: fn (Builder $query): Builder => $query
                            ->where('user_id', auth()->id())
                            ->orderBy('name'),
                    )
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->createOptionForm(fn (Schema $schema): Schema => TagResource::form($schema))
                    ->createOptionAction(fn (Action $action): Action => $action
                        ->modalHeading('Create tag')
                        ->authorize(fn (): bool => TagResource::canCreate()))
                    ->createOptionUsing(fn (array $data): int => Tag::create([
                        ...$data,
                        'user_id' => auth()->id(),
                    ])->getKey())
                    ->columnSpan(1),
                Textarea::make('notes')
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('title')
            ->paginated([5, 10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->columns([
                TextColumn::make('title')
                    ->wrap()
                    ->limit(50)
                    ->searchable()
                    ->weight(fn (Transaction $record): string => $record->transaction_date->isToday() ? 'bold' : 'normal'),
                TextColumn::make('amount')
                    ->formatStateUsing(fn (Transaction $record): string => static::formatSignedAmount($record))
                    ->color(fn (Transaction $record): string => $record->type === TransactionType::Income ? 'success' : 'danger')
                    ->sortable()
                    ->weight(fn (Transaction $record): string => $record->transaction_date->isToday() ? 'bold' : 'normal'),
                TextColumn::make('transaction_date')
                    ->date()
                    ->sortable()
                    ->weight(fn (Transaction $record): string => $record->transaction_date->isToday() ? 'bold' : 'normal'),
                TextColumn::make('category.name')
                    ->sortable()
                    ->searchable()
                    ->weight(fn (Transaction $record): string => $record->transaction_date->isToday() ? 'bold' : 'normal'),
                ViewColumn::make('tags')
                    ->view('filament.tables.columns.transaction-tags')
                    ->toggleable(),
                TextColumn::make('notes')
                    ->wrap()
                    ->limit(20)
                    ->weight(fn (Transaction $record): string => $record->transaction_date->isToday() ? 'bold' : 'normal')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('transaction_date', 'desc')
            ->filters([
                SelectFilter::make('category')
                    ->relationship('category', 'name')
                    ->preload()
                    ->searchable(),
                SelectFilter::make('tags')
                    ->relationship(
                        'tags',
                        'name',
                        fn (Builder $query): Builder => $query
                            ->where('user_id', auth()->id())
                            ->orderBy('name'),
                    )
                    ->multiple()
                    ->preload()
                    ->searchable()
                    ->indicateUsing(fn (array $data): array => static::tagFilterIndicators($data['values'] ?? [])),
                SelectFilter::make('type')
                    ->options([
                        'expense' => 'Expenses',
                        'income' => 'Income',
                    ]),
                Filter::make('created_at')
                    ->form([
                        Select::make('range')
                            ->label('Date range')
                            ->options(DateRange::class)
                            ->default(DateRange::Last30Days->value)
                            ->live(),
                        DatePicker::make('transaction_from')
                            ->visible(fn (Get $get): bool => static::isCustomDateRange($get('range'))),
                        DatePicker::make('transaction_until')
                            ->visible(fn (Get $get): bool => static::isCustomDateRange($get('range'))),
                    ])
                    ->indicateUsing(function (array $data): array {
                        $range = static::resolveDateRange($data['range'] ?? null);

                        if ($range && $range !== DateRange::Custom) {
                            return [
                                Indicator::make($range->getLabel())->removeField('range'),
                            ];
                        }

                        $indicators = [];

                        if ($data['transaction_from'] ?? null) {
                            $indicators[] = Indicator::make('From '.Carbon::parse($data['transaction_from'])->toFormattedDateString())
                                ->removeField('transaction_from');
                        }

                        if ($data['transaction_until'] ?? null) {
                            $indicators[] = Indicator::make('Until '.Carbon::parse($data['transaction_until'])->toFormattedDateString())
                                ->removeField('transaction_until');
                        }

                        return $indicators;
                    })
                    ->query(function (Builder $query, array $data): Builder {
                        $range = static::resolveDateRange($data['range'] ?? null);

                        [$from, $until] = match (true) {
                            $range === null => [null, null],
                            $range === DateRange::Custom => [$data['transaction_from'] ?? null, $data['transaction_until'] ?? null],
                            default => $range->dates(),
                        };

                        return $query
                            ->when(
                                $from,
                                fn (Builder $query, $date): Builder => $query->whereDate('transaction_date', '>=', $date),
                            )
                            ->when(
                                $until,
                                fn (Builder $query, $date): Builder => $query->whereDate('transaction_date', '<=', $date),
                            );
                    }),
            ])
            ->filtersFormColumns(3)
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    DeleteAction::make(),
                    ForceDeleteAction::make(),
                    RestoreAction::make(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('assignTags')
                        ->label('Assign tags')
                        ->icon(Heroicon::OutlinedHashtag)
                        ->modalHeading('Assign tags to selected transactions')
                        ->modalDescription('Existing tags will be kept.')
                        ->modalSubmitActionLabel('Assign tags')
                        ->authorizeIndividualRecords(fn (Transaction $record): bool => $record->user_id === auth()->id() && static::canEdit($record))
                        ->schema([
                            Select::make('tags')
                                ->label('Tags')
                                ->options(fn (): array => Tag::query()
                                    ->where('user_id', auth()->id())
                                    ->orderBy('name')
                                    ->pluck('name', 'id')
                                    ->all())
                                ->multiple()
                                ->searchable()
                                ->preload()
                                ->required(),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            foreach ($records as $record) {
                                $record->tags()->syncWithoutDetaching($data['tags']);
                            }
                        })
                        ->databaseTransaction()
                        ->successNotificationTitle('Tags assigned')
                        ->failureNotificationTitle('Tags could not be assigned to some selected transactions')
                        ->deselectRecordsAfterCompletion(),
                    ExportBulkAction::make()
                        ->exporter(TransactionExporter::class)
                        ->label('Export selected'),
                    DeleteBulkAction::make(),
                ]),
                ImportAction::make()
                    ->importer(TransactionImporter::class),
                ExportAction::make()
                    ->exporter(TransactionExporter::class),
            ]);
    }

    /**
     * Resolve the date range from the form state.
     */
    protected static function resolveDateRange(DateRange|string|null $range): ?DateRange
    {
        return $range instanceof DateRange ? $range : DateRange::tryFrom((string) $range);
    }

    /**
     * Build tag badge for filter indicators.
     *
     * @param  array<int|string>  $tagIds
     * @return array<Indicator>
     */
    protected static function tagFilterIndicators(array $tagIds): array
    {
        if (blank($tagIds)) {
            return [];
        }

        return Tag::query()
            ->where('user_id', auth()->id())
            ->whereKey($tagIds)
            ->orderBy('name')
            ->get()
            ->map(fn (Tag $tag): Indicator => Indicator::make($tag->name)
                ->color(TagBadge::filamentColor($tag->color))
                ->removeLivewireClickHandler("removeTagFilter({$tag->getKey()})"))
            ->all();
    }

    protected static function isCustomDateRange(DateRange|string|null $range): bool
    {
        return static::resolveDateRange($range) === DateRange::Custom;
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageTransactions::route('/'),
            'edit' => EditTransaction::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('user_id', auth()->id())
            ->with([
                'tags' => fn (BelongsToMany $query): BelongsToMany => $query
                    ->where('user_id', auth()->id())
                    ->orderBy('name'),
            ]);
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        // sort by recentness
        return parent::getGlobalSearchEloquentQuery()
            ->with('category')
            ->orderByDesc('transaction_date')
            ->orderByDesc('id');
    }

    /**
     * Customize the search card to include extra details
     *
     * @param  Transaction  $record
     * @return array<string, string>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        $details = [
            'Date' => $record->transaction_date->toFormattedDateString(),
            'Amount' => static::formatSignedAmount($record),
        ];

        if ($record->category) {
            $details['Category'] = $record->category->name;
        }

        if ($record->tags->isNotEmpty()) {
            $details['Tags'] = $record->tags->pluck('name')->join(', ');
        }

        return $details;
    }

    /**
     * Prefix amount with +/- signs based on transaction type.
     */
    protected static function formatSignedAmount(Transaction $record): string
    {
        return auth()->user()->formatSignedMoney(
            $record->amount,
            isPositive: $record->type === TransactionType::Income,
        );
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }
}
