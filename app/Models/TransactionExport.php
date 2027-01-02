<?php

namespace App\Models;

use App\Enums\ExportFormat;
use App\Enums\ExportStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class TransactionExport extends Model
{
    use HasFactory, Prunable;

    public const int RETENTION_DAYS = 7;

    protected $fillable = [
        'user_id',
        'format',
        'status',
        'columns',
        'filters',
        'total_rows',
        'processed_rows',
        'successful_rows',
        'failed_rows',
        'snapshot_max_id',
        'file_disk',
        'file_path',
        'file_name',
        'file_size',
        'checksum_sha256',
        'error',
        'started_at',
        'completed_at',
        'failed_at',
        'expires_at',
    ];

    protected $attributes = [
        'status' => 'queued',
        'total_rows' => 0,
        'processed_rows' => 0,
        'successful_rows' => 0,
        'failed_rows' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'format' => ExportFormat::class,
            'status' => ExportStatus::class,
            'columns' => 'array',
            'filters' => 'array',
            'total_rows' => 'integer',
            'processed_rows' => 'integer',
            'successful_rows' => 'integer',
            'failed_rows' => 'integer',
            'snapshot_max_id' => 'integer',
            'file_size' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'failed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function effectiveStatus(): ExportStatus
    {
        if ($this->status === ExportStatus::Completed && $this->expires_at?->isPast()) {
            return ExportStatus::Expired;
        }

        return $this->status;
    }

    public function isCompleted(): bool
    {
        return $this->effectiveStatus() === ExportStatus::Completed;
    }

    public function progressPercentage(): int
    {
        if ($this->effectiveStatus() === ExportStatus::Completed) {
            return 100;
        }

        if ($this->total_rows <= 0) {
            return 0;
        }

        return min(100, (int) floor($this->processed_rows / $this->total_rows * 100));
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now());
    }

    protected function pruning(): void
    {
        if ($this->file_disk === null && $this->file_path === null) {
            return;
        }

        $disk = $this->file_disk ?? config('filesystems.default', 'local');

        Storage::disk($disk)->deleteDirectory("transaction_exports/{$this->getKey()}");
    }
}
