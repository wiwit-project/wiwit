<?php

namespace App\Filament\Exports;

use App\Models\Transaction;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

class TransactionExporter extends Exporter
{
    protected static ?string $model = Transaction::class;

    public static function getColumns(): array
    {
        $columns = [
            ExportColumn::make('id')
                ->label('ID'),
            ExportColumn::make('title'),
            ExportColumn::make('type'),
            ExportColumn::make('amount'),
            ExportColumn::make('original_currency'),
            ExportColumn::make('original_amount'),
            ExportColumn::make('exchange_rate'),
            ExportColumn::make('category.name')
                ->label('Category'),
            ExportColumn::make('tags.name')
                ->label('Tags'),
            ExportColumn::make('notes'),
            ExportColumn::make('transaction_date'),
            ExportColumn::make('created_at'),
            ExportColumn::make('updated_at'),
        ];

        return array_map(
            static fn (ExportColumn $column): ExportColumn => $column->preventFormulaInjection(),
            $columns,
        );
    }

    public static function modifyQuery(Builder $query): Builder
    {
        return $query->with([
            'category',
            'tags' => fn (BelongsToMany $query): BelongsToMany => $query->orderBy('name'),
        ]);
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Your transaction export has completed and '.Str::of('row')->counted($export->successful_rows).' exported.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' '.Str::of('row')->counted($failedRowsCount).' failed to export.';
        }

        return $body;
    }
}
