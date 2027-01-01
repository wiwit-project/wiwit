<?php

namespace Database\Factories;

use App\Enums\ExportFormat;
use App\Enums\ExportStatus;
use App\Models\TransactionExport;
use App\Models\User;
use App\Support\Exports\TransactionExportFormatter;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TransactionExport>
 */
class TransactionExportFactory extends Factory
{
    protected $model = TransactionExport::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'format' => ExportFormat::Csv,
            'status' => ExportStatus::Queued,
            'columns' => TransactionExportFormatter::availableColumns(),
            'filters' => null,
            'total_rows' => 0,
            'processed_rows' => 0,
            'successful_rows' => 0,
            'failed_rows' => 0,
            'snapshot_max_id' => null,
        ];
    }

    public function xlsx(): static
    {
        return $this->state(fn (): array => [
            'format' => ExportFormat::Xlsx,
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => ExportStatus::Completed,
            'total_rows' => 1,
            'processed_rows' => 1,
            'successful_rows' => 1,
            'file_disk' => config('filesystems.default', 'local'),
            'file_name' => 'transactions-export.csv',
            'file_size' => 10,
            'checksum_sha256' => str_repeat('a', 64),
            'started_at' => now(),
            'completed_at' => now(),
            'expires_at' => now()->addDays(TransactionExport::RETENTION_DAYS),
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn (): array => [
            'status' => ExportStatus::Failed,
            'error' => 'The export could not be completed.',
            'failed_at' => now(),
            'expires_at' => now()->addDays(TransactionExport::RETENTION_DAYS),
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn (): array => [
            'status' => ExportStatus::Completed,
            'completed_at' => now()->subDays(8),
            'expires_at' => now()->subMinute(),
        ]);
    }
}
