<?php

namespace App\Support\Exports;

use App\Filament\Exports\TransactionExporter;
use App\Models\Transaction;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Models\Export as FilamentExport;

/**
 * Formats transaction rows using the same Filament exporter columns as the UI.
 */
class TransactionExportFormatter
{
    /**
     * @var array<string, string>
     */
    private array $labels;

    private TransactionExporter $exporter;

    /**
     * @param  list<string>  $columnNames
     */
    public function __construct(private readonly array $columnNames)
    {
        $columns = collect(TransactionExporter::getVisibleColumns())
            ->keyBy(fn (ExportColumn $column): string => $column->getName());

        $this->labels = collect($columnNames)
            ->mapWithKeys(fn (string $name): array => [$name => (string) $columns[$name]->getLabel()])
            ->all();

        $this->exporter = new TransactionExporter(
            export: new FilamentExport,
            columnMap: $this->labels,
            options: [],
        );
    }

    /**
     * @return list<string>
     */
    public static function availableColumns(): array
    {
        return array_map(
            static fn (ExportColumn $column): string => $column->getName(),
            TransactionExporter::getVisibleColumns(),
        );
    }

    /**
     * @return list<string|null>
     */
    public function headers(): array
    {
        $columns = $this->exporter->getCachedColumns();

        return array_map(
            fn (string $name): ?string => $columns[$name]->formatLabel($this->labels[$name]),
            $this->columnNames,
        );
    }

    /**
     * @return list<string|null>
     */
    public function format(Transaction $transaction): array
    {
        return ($this->exporter)($transaction);
    }
}
