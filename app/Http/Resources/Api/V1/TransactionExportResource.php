<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\ExportStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

class TransactionExportResource extends JsonResource
{
    public static $wrap = null;

    private const int DOWNLOAD_URL_TTL_MINUTES = 15;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $status = $this->resource->effectiveStatus();
        $links = [
            'self' => ['href' => route('api.v1.transactions.exports.show', $this->resource), 'method' => 'GET'],
        ];

        $result = null;

        if ($status === ExportStatus::Completed) {
            $links['download'] = [
                'href' => route('api.v1.transactions.exports.download', $this->resource),
                'method' => 'GET',
            ];

            $result = [
                'successful_rows' => $this->successful_rows,
                'failed_rows' => $this->failed_rows,
                'file_name' => $this->file_name,
                'size_bytes' => $this->file_size,
                'checksum_sha256' => $this->checksum_sha256,
                'download_url' => URL::temporarySignedRoute(
                    'api.v1.transactions.exports.file',
                    now()->addMinutes(self::DOWNLOAD_URL_TTL_MINUTES),
                    ['export' => $this->getKey()],
                ),
            ];
        }

        $error = null;

        if ($status === ExportStatus::Failed) {
            $error = [
                'type' => '/problems/export-failed',
                'title' => 'Export failed',
                'detail' => $this->error ?? 'The export could not be completed.',
            ];
        }

        return [
            'id' => $this->getKey(),
            'status' => $status->value,
            'format' => $this->format->value,
            'columns' => $this->columns,
            'filters' => $this->filters,
            'progress' => [
                'processed_rows' => $this->processed_rows,
                'total_rows' => $this->total_rows,
                'percentage' => $this->resource->progressPercentage(),
            ],
            'result' => $result,
            'error' => $error,
            'created_at' => $this->created_at->toISOString(),
            'started_at' => $this->started_at?->toISOString(),
            'completed_at' => $this->completed_at?->toISOString(),
            'failed_at' => $this->failed_at?->toISOString(),
            'expires_at' => $this->expires_at?->toISOString(),
            'links' => $links,
        ];
    }
}
