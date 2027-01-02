<?php

namespace App\Jobs;

use App\Enums\ExportStatus;
use App\Filament\Exports\TransactionExporter;
use App\Models\Transaction;
use App\Models\TransactionExport;
use App\Support\Exports\ExportFileWriter;
use App\Support\Exports\TransactionExportFormatter;
use App\Support\Transactions\TransactionFilters;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class GenerateTransactionExport implements ShouldQueue
{
    use Queueable;

    private const int CHUNK_SIZE = 500;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [30, 120, 300];

    public int $timeout = 90;

    public function __construct(public TransactionExport $export) {}

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("transaction-export:{$this->export->getKey()}"))->expireAfter(120),
        ];
    }

    public function handle(): void
    {
        $export = $this->export->fresh();

        if (! $export instanceof TransactionExport) {
            return;
        }

        if ($export->status === ExportStatus::Completed) {
            return;
        }

        $diskName = $export->file_disk ?? config('filesystems.default', 'local');

        $export->update([
            'status' => ExportStatus::Processing,
            'started_at' => now(),
            'completed_at' => null,
            'failed_at' => null,
            'error' => null,
            'processed_rows' => 0,
            'successful_rows' => 0,
            'failed_rows' => 0,
            'file_disk' => $diskName,
            'file_path' => null,
            'file_name' => null,
            'file_size' => null,
            'checksum_sha256' => null,
            'expires_at' => null,
        ]);

        $tempPath = tempnam(sys_get_temp_dir(), 'transaction-export-');

        if ($tempPath === false) {
            throw new RuntimeException('Unable to create a temporary export file.');
        }

        $writer = new ExportFileWriter($export->format, $tempPath);

        try {
            $writer->open();

            $makeFormatter = fn (): TransactionExportFormatter => new TransactionExportFormatter($export->columns);

            $writer->writeRow($makeFormatter()->headers());

            $query = Transaction::query()
                ->where('user_id', $export->user_id)
                ->when(
                    $export->snapshot_max_id !== null,
                    fn ($query) => $query->where('transactions.id', '<=', $export->snapshot_max_id),
                );

            TransactionFilters::apply($query, $export->filters ?? []);
            $query = TransactionExporter::modifyQuery($query);

            $query->chunkById(self::CHUNK_SIZE, function (Collection $transactions) use ($export, $writer, $makeFormatter): void {
                $formatter = $makeFormatter();
                $successful = 0;
                $failed = 0;

                foreach ($transactions as $transaction) {
                    try {
                        $writer->writeRow($formatter->format($transaction));
                        $successful++;
                    } catch (Throwable $exception) {
                        report($exception);
                        $failed++;
                    }
                }

                TransactionExport::query()
                    ->whereKey($export->getKey())
                    ->incrementEach([
                        'processed_rows' => $transactions->count(),
                        'successful_rows' => $successful,
                        'failed_rows' => $failed,
                    ]);
            });

            $writer->close();

            $fileName = "transactions-export-{$export->getKey()}.{$export->format->extension()}";
            $path = "transaction_exports/{$export->getKey()}/{$fileName}";
            $stream = fopen($tempPath, 'rb');

            if ($stream === false) {
                throw new RuntimeException('Unable to read the temporary export file.');
            }

            try {
                $stored = Storage::disk($diskName)->put($path, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            if (! $stored) {
                throw new RuntimeException('Unable to store the export file.');
            }

            $size = filesize($tempPath);

            $export->update([
                'status' => ExportStatus::Completed,
                'file_disk' => $diskName,
                'file_path' => $path,
                'file_name' => $fileName,
                'file_size' => $size === false ? 0 : $size,
                'checksum_sha256' => hash_file('sha256', $tempPath) ?: null,
                'completed_at' => now(),
                'expires_at' => now()->addDays(TransactionExport::RETENTION_DAYS),
            ]);
        } finally {
            try {
                $writer->close();
            } catch (Throwable) {
                // The original failure is more useful than a secondary close error.
            }

            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    public function failed(?Throwable $exception): void
    {
        $export = TransactionExport::query()->find($this->export->getKey());

        if (! $export instanceof TransactionExport) {
            return;
        }

        $diskName = $export->file_disk ?? config('filesystems.default', 'local');

        Storage::disk($diskName)->deleteDirectory("transaction_exports/{$export->getKey()}");

        $export->update([
            'status' => ExportStatus::Failed,
            'error' => 'The export could not be completed.',
            'failed_at' => now(),
            'expires_at' => now()->addDays(TransactionExport::RETENTION_DAYS),
        ]);

        Log::error('Transaction export failed.', [
            'transaction_export_id' => $export->getKey(),
            'exception' => $exception,
        ]);
    }
}
