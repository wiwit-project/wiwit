<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ExportFormat;
use App\Enums\ExportStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\TransactionExportResource;
use App\Jobs\GenerateTransactionExport;
use App\Models\Transaction;
use App\Models\TransactionExport;
use App\Support\Exports\TransactionExportFormatter;
use App\Support\Transactions\TransactionFilters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Knuckles\Scribe\Attributes\Response as ScribeResponse;
use Knuckles\Scribe\Attributes\ResponseFromApiResource;
use Knuckles\Scribe\Attributes\Unauthenticated;
use Symfony\Component\HttpFoundation\Response;

/**
 * @group Transactions
 *
 * Manage transactions.
 *
 * @authenticated
 */
class TransactionExportController extends Controller
{
    private const int CREATE_RETRY_AFTER_SECONDS = 5;

    private const int STATUS_RETRY_AFTER_SECONDS = 3;

    /**
     * Create a transaction export
     *
     * Queues a CSV or XLSX export of transactions matching the filters and returns a status URL.
     *
     * @bodyParam format string required The export format. Enum: csv, xlsx Example: csv
     * @bodyParam columns string[] Optional column keys to include, in order. Omit or pass an empty array for all columns. Allowed: id, title, type, amount, original_currency, original_amount, exchange_rate, category.name, tags.name, notes, transaction_date, created_at, updated_at. Example: ["id","title","amount"]
     * @bodyParam category_id integer Filter by an owned category ID. Example: 1
     * @bodyParam tag_ids integer[] Filter by owned tag IDs. Returns transactions with any of the tags. Example: [1, 2]
     * @bodyParam date_from string Include transactions on or after this date in YYYY-MM-DD format. Example: 2026-01-01
     * @bodyParam date_to string Include transactions on or before this date in YYYY-MM-DD format. Example: 2026-12-31
     */
    #[ResponseFromApiResource(TransactionExportResource::class, TransactionExport::class, status: 202)]
    public function store(Request $request): JsonResponse
    {
        $availableColumns = TransactionExportFormatter::availableColumns();

        $validated = validator($request->all(), [
            'format' => ['required', Rule::enum(ExportFormat::class)],
            'columns' => ['sometimes', 'nullable', 'array', 'list'],
            'columns.*' => ['required', 'string', 'distinct', Rule::in($availableColumns)],
            ...Arr::except(TransactionFilters::rules($request->user()->getKey()), ['type']),
        ])->validate();

        $columns = filled($validated['columns'] ?? null)
            ? array_values($validated['columns'])
            : $availableColumns;
        $filters = Arr::only($validated, ['category_id', 'tag_ids', 'date_from', 'date_to']);

        $query = Transaction::query()->where('user_id', $request->user()->getKey());
        TransactionFilters::apply($query, $filters);
        $totalRows = (int) (clone $query)->count();
        // 0 freezes an empty result set so rows created later are never exported.
        $snapshotMaxId = (int) ((clone $query)->max('transactions.id') ?? 0);

        $export = TransactionExport::create([
            'user_id' => $request->user()->getKey(),
            'format' => ExportFormat::from($validated['format']),
            'status' => ExportStatus::Queued,
            'columns' => $columns,
            'filters' => $filters === [] ? null : $filters,
            'total_rows' => $totalRows,
            'snapshot_max_id' => $snapshotMaxId,
        ]);

        GenerateTransactionExport::dispatch($export);

        return (new TransactionExportResource($export))
            ->response()
            ->setStatusCode(202)
            ->header('Location', route('api.v1.transactions.exports.show', $export))
            ->header('Retry-After', (string) self::CREATE_RETRY_AFTER_SECONDS);
    }

    /**
     * Show a transaction export
     *
     * Returns the export status, progress, and download link when completed.
     * Pending exports include a Retry-After header.
     *
     * @responseField status Export lifecycle state: queued, processing, completed, failed, or expired.
     * @responseField progress.processed_rows Rows processed so far.
     * @responseField progress.total_rows Rows matching the export filters when it was requested.
     * @responseField progress.percentage Completion percentage from 0 to 100.
     * @responseField result Download metadata and a short-lived signed download_url when completed.
     * @responseField error Problem details when the export failed.
     */
    #[ResponseFromApiResource(TransactionExportResource::class, TransactionExport::class, factoryStates: ['completed'])]
    public function show(Request $request, string $export): JsonResponse
    {
        $model = $this->find($request, $export);
        $response = (new TransactionExportResource($model))->response();

        if ($model->effectiveStatus()->isPending()) {
            $response->header('Retry-After', (string) self::STATUS_RETRY_AFTER_SECONDS);
        }

        return $response;
    }

    /**
     * Download a transaction export
     *
     * Streams the completed CSV or XLSX export file.
     * Returns application/problem+json when the export is not ready, failed, or expired.
     */
    #[ScribeResponse(
        content: "id,title,amount\n1,Lunch,12.30",
        status: 200,
        description: 'The export file stream (CSV or XLSX).',
    )]
    public function download(Request $request, string $export): Response
    {
        return $this->downloadResponse($this->find($request, $export));
    }

    /**
     * Download a transaction export using a signed URL
     *
     * Streams the file using the short-lived signed URL returned in result.download_url.
     * Requires no bearer token, but the URL signature and expiry must be valid.
     *
     * @queryParam expires integer required Unix timestamp when the signed URL expires. Example: 1784073600
     * @queryParam signature string required HMAC signature for the download URL. Example: 5f2c1d0e...
     */
    #[Unauthenticated]
    #[ScribeResponse(
        content: "id,title,amount\n1,Lunch,12.30",
        status: 200,
        description: 'The export file stream (CSV or XLSX).',
    )]
    public function file(string $export): Response
    {
        return $this->downloadResponse(TransactionExport::query()->findOrFail($export));
    }

    private function find(Request $request, string $id): TransactionExport
    {
        return TransactionExport::query()
            ->where('user_id', $request->user()->getKey())
            ->findOrFail($id);
    }

    private function downloadResponse(TransactionExport $export): Response
    {
        $status = $export->effectiveStatus();

        if ($status === ExportStatus::Expired) {
            return $this->problem(410, '/problems/export-expired', 'Export expired', 'The export file has expired and is no longer available.');
        }

        if ($status === ExportStatus::Failed) {
            return $this->problem(409, '/problems/export-failed', 'Export failed', 'The export did not complete successfully.');
        }

        if ($status !== ExportStatus::Completed) {
            $response = $this->problem(409, '/problems/export-not-ready', 'Export not ready', 'The export has not completed yet.');
            $response->headers->set('Retry-After', (string) self::STATUS_RETRY_AFTER_SECONDS);

            return $response;
        }

        $disk = Storage::disk($export->file_disk ?? config('filesystems.default', 'local'));

        if ($export->file_path === null || $export->file_name === null || ! $disk->exists($export->file_path)) {
            return $this->problem(410, '/problems/export-expired', 'Export expired', 'The export file is no longer available.');
        }

        return $disk->download($export->file_path, $export->file_name, [
            'Content-Type' => $export->format->mimeType(),
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function problem(int $status, string $type, string $title, string $detail): JsonResponse
    {
        return response()->json([
            'type' => $type,
            'title' => $title,
            'status' => $status,
            'detail' => $detail,
            'instance' => request()->getRequestUri(),
        ], $status, ['Content-Type' => 'application/problem+json']);
    }
}
