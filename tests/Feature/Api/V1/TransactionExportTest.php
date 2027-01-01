<?php

use App\Enums\ExportFormat;
use App\Enums\ExportStatus;
use App\Jobs\GenerateTransactionExport;
use App\Models\Category;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\TransactionExport;
use App\Models\User;
use App\Support\Exports\TransactionExportFormatter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

beforeEach(function () {
    config(['filesystems.default' => 'local']);
    Storage::fake('local');
});

it('enforces authentication and token abilities', function () {
    $user = User::factory()->create();
    $export = TransactionExport::factory()->for($user)->completed()->create();

    $this->postJson('/api/v1/transactions/exports', ['format' => 'csv'])
        ->assertUnauthorized()
        ->assertJsonPath('type', '/problems/unauthenticated');
    $this->getJson("/api/v1/transactions/exports/{$export->id}")
        ->assertUnauthorized();
    $this->getJson("/api/v1/transactions/exports/{$export->id}/download")
        ->assertUnauthorized();

    Sanctum::actingAs($user, ['create']);
    $this->postJson('/api/v1/transactions/exports', ['format' => 'csv'])
        ->assertForbidden()
        ->assertJsonPath('type', '/problems/insufficient-ability');
    $this->getJson("/api/v1/transactions/exports/{$export->id}")->assertForbidden();
    $this->getJson("/api/v1/transactions/exports/{$export->id}/download")->assertForbidden();

    Sanctum::actingAs($user, ['view']);
    $this->getJson("/api/v1/transactions/exports/{$export->id}")->assertOk();
});

it('creates an export with ordered columns filters and a row snapshot', function () {
    Queue::fake();

    $user = User::factory()->create();
    $category = Category::create(['user_id' => $user->id, 'name' => 'Food']);
    $tag = Tag::factory()->for($user)->create();
    $matching = Transaction::factory()->expense()->for($user)->for($category)->create(['transaction_date' => '2026-07-10']);
    $matching->tags()->attach($tag);
    $income = Transaction::factory()->income()->for($user)->for($category)->create(['transaction_date' => '2026-07-10']);
    $income->tags()->attach($tag);
    Transaction::factory()->expense()->for($user)->for($category)->create(['transaction_date' => '2026-08-01']);

    Sanctum::actingAs($user, ['view']);

    $response = $this->postJson('/api/v1/transactions/exports', [
        'format' => 'csv',
        'columns' => ['title', 'amount', 'id'],
        'category_id' => $category->id,
        'tag_ids' => [$tag->id],
        'date_from' => '2026-07-01',
        'date_to' => '2026-07-31',
    ])->assertStatus(202)
        ->assertHeader('Location', 'http://127.0.0.1:8000/api/v1/transactions/exports/1')
        ->assertHeader('Retry-After', '5')
        ->assertJsonPath('id', 1)
        ->assertJsonPath('status', 'queued')
        ->assertJsonPath('format', 'csv')
        ->assertJsonPath('columns', ['title', 'amount', 'id'])
        ->assertJsonPath('filters.category_id', $category->id)
        ->assertJsonMissingPath('filters.type')
        ->assertJsonPath('progress.total_rows', 2)
        ->assertJsonPath('progress.processed_rows', 0)
        ->assertJsonPath('progress.percentage', 0)
        ->assertJsonPath('result', null)
        ->assertJsonPath('links.self.href', 'http://127.0.0.1:8000/api/v1/transactions/exports/1');

    $export = TransactionExport::query()->firstOrFail();
    expect($export->user_id)->toBe($user->id)
        ->and($export->status)->toBe(ExportStatus::Queued)
        ->and($export->format)->toBe(ExportFormat::Csv)
        ->and($export->columns)->toBe(['title', 'amount', 'id'])
        ->and($export->filters)->toMatchArray([
            'category_id' => $category->id,
            'tag_ids' => [$tag->id],
            'date_from' => '2026-07-01',
            'date_to' => '2026-07-31',
        ])
        ->and($export->filters)->not->toHaveKey('type')
        ->and($export->total_rows)->toBe(2)
        ->and($export->snapshot_max_id)->toBe(max($matching->id, $income->id));

    Queue::assertPushed(GenerateTransactionExport::class, fn (GenerateTransactionExport $job): bool => $job->export->is($export));
    expect($response->headers->get('Content-Type'))->toContain('application/json');
});

it('defaults to all available columns when columns are omitted or empty', function () {
    Queue::fake();

    $user = User::factory()->create();
    Sanctum::actingAs($user, ['view']);

    $this->postJson('/api/v1/transactions/exports', ['format' => 'csv'])
        ->assertStatus(202)
        ->assertJsonPath('columns', TransactionExportFormatter::availableColumns());

    $this->postJson('/api/v1/transactions/exports', ['format' => 'xlsx', 'columns' => []])
        ->assertStatus(202)
        ->assertJsonPath('columns', TransactionExportFormatter::availableColumns());

    Queue::assertPushed(GenerateTransactionExport::class, 2);
});

it('validates export requests and restricts filters to owned records', function () {
    Queue::fake();

    $user = User::factory()->create();
    $other = User::factory()->create();
    $otherCategory = Category::create(['user_id' => $other->id, 'name' => 'Other']);
    $otherTag = Tag::factory()->for($other)->create();

    Sanctum::actingAs($user, ['view']);

    $this->postJson('/api/v1/transactions/exports', [])
        ->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('type', '/problems/validation-failed')
        ->assertJsonStructure(['errors' => ['format']]);

    $this->postJson('/api/v1/transactions/exports', [
        'format' => 'pdf',
        'columns' => ['id', 'id', 'unknown'],
        'category_id' => $otherCategory->id,
        'tag_ids' => [$otherTag->id],
        'date_from' => '2026-07-31',
        'date_to' => '2026-07-01',
    ])->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['format', 'columns.0', 'columns.1', 'columns.2', 'category_id', 'tag_ids', 'date_to']]);

    Queue::assertNothingPushed();
});

it('requires a JSON content type to create an export', function () {
    Queue::fake();

    $user = User::factory()->create();
    Sanctum::actingAs($user, ['view']);

    $this->call(
        'POST',
        '/api/v1/transactions/exports',
        [],
        [],
        [],
        ['HTTP_ACCEPT' => 'application/json'],
        json_encode(['format' => 'csv'], JSON_THROW_ON_ERROR),
    )->assertUnsupportedMediaType()
        ->assertJsonPath('type', '/problems/unsupported-media-type');
});

it('isolates exports between users', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $export = TransactionExport::factory()->for($user)->completed()->create();

    Sanctum::actingAs($other, ['view']);

    $this->getJson("/api/v1/transactions/exports/{$export->id}")
        ->assertNotFound()
        ->assertJsonPath('type', '/problems/not-found')
        ->assertJsonPath('detail', 'The requested export was not found.');
    $this->getJson("/api/v1/transactions/exports/{$export->id}/download")
        ->assertNotFound()
        ->assertJsonPath('detail', 'The requested export was not found.');
});

it('generates a CSV export with headers progress and formula protection', function () {
    $user = User::factory()->create();
    $category = Category::create(['user_id' => $user->id, 'name' => 'Food']);
    $tag = Tag::factory()->for($user)->create(['name' => 'Family']);
    $transaction = Transaction::factory()->expense()->for($user)->for($category)->create([
        'title' => '=SUM(A1:A2)',
        'amount' => '12.30',
        'notes' => 'Team, "lunch"',
        'transaction_date' => '2026-07-11',
    ]);
    $transaction->tags()->attach($tag);

    $export = TransactionExport::factory()->for($user)->create([
        'format' => ExportFormat::Csv,
        'columns' => ['id', 'title', 'amount', 'category.name', 'tags.name', 'notes', 'transaction_date'],
        'total_rows' => 1,
        'snapshot_max_id' => $transaction->id,
    ]);

    (new GenerateTransactionExport($export))->handle();

    $export->refresh();
    expect($export->status)->toBe(ExportStatus::Completed)
        ->and($export->processed_rows)->toBe(1)
        ->and($export->successful_rows)->toBe(1)
        ->and($export->failed_rows)->toBe(0)
        ->and($export->file_path)->toBe("transaction_exports/{$export->id}/transactions-export-{$export->id}.csv")
        ->and($export->file_name)->toBe("transactions-export-{$export->id}.csv")
        ->and($export->checksum_sha256)->toBe(hash('sha256', Storage::disk('local')->get($export->file_path)))
        ->and($export->file_size)->toBe(Storage::disk('local')->size($export->file_path))
        ->and($export->completed_at)->not->toBeNull()
        ->and($export->expires_at->isFuture())->toBeTrue();

    $content = Storage::disk('local')->get($export->file_path);
    expect(str_starts_with($content, "\xEF\xBB\xBF"))->toBeTrue();

    $rows = array_map(
        static fn (string $line): array => str_getcsv($line, ',', '"', ''),
        array_values(array_filter(explode("\n", trim(substr($content, 3))))),
    );

    expect($rows[0])->toBe(['ID', 'Title', 'Amount', 'Category', 'Tags', 'Notes', 'Transaction date'])
        ->and($rows[1][0])->toBe((string) $transaction->id)
        ->and($rows[1][1])->toBe("'=SUM(A1:A2)")
        ->and($rows[1][2])->toBe('12.30')
        ->and($rows[1][3])->toBe('Food')
        ->and($rows[1][4])->toBe('Family')
        ->and($rows[1][5])->toBe('Team, "lunch"')
        ->and($rows[1][6])->toBe('2026-07-11 00:00:00');
});

it('generates an XLSX export', function () {
    $user = User::factory()->create();
    $transaction = Transaction::factory()->expense()->for($user)->create([
        'title' => 'Lunch',
        'amount' => '12.30',
    ]);

    $export = TransactionExport::factory()->for($user)->xlsx()->create([
        'columns' => ['id', 'title', 'amount'],
        'total_rows' => 1,
        'snapshot_max_id' => $transaction->id,
    ]);

    (new GenerateTransactionExport($export))->handle();

    $export->refresh();
    expect($export->status)->toBe(ExportStatus::Completed)
        ->and($export->file_path)->toBe("transaction_exports/{$export->id}/transactions-export-{$export->id}.xlsx");

    $path = Storage::disk('local')->path($export->file_path);
    $reader = new XlsxReader;
    $reader->open($path);
    $rows = [];

    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = array_map(static fn ($cell) => $cell->getValue(), $row->getCells());
        }
    }

    $reader->close();

    expect($rows)->toBe([
        ['ID', 'Title', 'Amount'],
        [(string) $transaction->id, 'Lunch', '12.30'],
    ]);
});

it('freezes the export data set at request time', function () {
    $user = User::factory()->create();
    $first = Transaction::factory()->expense()->for($user)->create(['title' => 'First']);
    $export = TransactionExport::factory()->for($user)->create([
        'format' => ExportFormat::Csv,
        'columns' => ['title'],
        'total_rows' => 1,
        'snapshot_max_id' => $first->id,
    ]);

    Transaction::factory()->expense()->for($user)->create(['title' => 'Added later']);

    (new GenerateTransactionExport($export))->handle();

    $content = Storage::disk('local')->get($export->refresh()->file_path);

    expect($content)->toContain('First')
        ->and($content)->not->toContain('Added later');
});

it('does not include later transactions when the initial export matched nothing', function () {
    Queue::fake();

    $user = User::factory()->create();
    Transaction::factory()->expense()->for($user)->create(['transaction_date' => '2026-07-10']);
    Sanctum::actingAs($user, ['view']);

    $this->postJson('/api/v1/transactions/exports', [
        'format' => 'csv',
        'columns' => ['title'],
        'date_from' => '2026-08-01',
    ])->assertStatus(202)
        ->assertJsonPath('progress.total_rows', 0);

    $export = TransactionExport::query()->firstOrFail();
    expect($export->snapshot_max_id)->toBe(0);

    Transaction::factory()->expense()->for($user)->create([
        'title' => 'Created later',
        'transaction_date' => '2026-08-02',
    ]);

    (new GenerateTransactionExport($export))->handle();

    $content = Storage::disk('local')->get($export->refresh()->file_path);
    $lines = array_values(array_filter(explode("\n", trim(substr($content, 3)))));

    expect($lines)->toBe(['Title'])
        ->and($export->processed_rows)->toBe(0);
});

it('filters exported rows and respects selected columns', function () {
    $user = User::factory()->create();
    $category = Category::create(['user_id' => $user->id, 'name' => 'Food']);
    $tag = Tag::factory()->for($user)->create();
    $matching = Transaction::factory()->expense()->for($user)->for($category)->create(['title' => 'Included expense']);
    $matching->tags()->attach($tag);
    $income = Transaction::factory()->income()->for($user)->for($category)->create(['title' => 'Included income']);
    $income->tags()->attach($tag);
    Transaction::factory()->expense()->for($user)->create(['title' => 'Wrong category']);

    $export = TransactionExport::factory()->for($user)->create([
        'format' => ExportFormat::Csv,
        'columns' => ['title'],
        'filters' => [
            'category_id' => $category->id,
            'tag_ids' => [$tag->id],
        ],
        'total_rows' => 2,
        'snapshot_max_id' => Transaction::query()->max('id'),
    ]);

    (new GenerateTransactionExport($export))->handle();

    $content = Storage::disk('local')->get($export->refresh()->file_path);
    $lines = array_values(array_filter(explode("\n", trim(substr($content, 3)))));

    expect($lines)->toHaveCount(3)
        ->and($lines[0])->toBe('Title')
        ->and($lines[1])->toBe('"Included expense"')
        ->and($lines[2])->toBe('"Included income"');
});

it('handles export job failures and cleans up files', function () {
    $user = User::factory()->create();
    $export = TransactionExport::factory()->for($user)->create([
        'file_path' => 'transaction_exports/1/transactions-export-1.csv',
    ]);
    Storage::disk('local')->put('transaction_exports/1/transactions-export-1.csv', 'data');

    (new GenerateTransactionExport($export))->failed(new RuntimeException('Database connection details leaked'));

    $export->refresh();
    expect($export->status)->toBe(ExportStatus::Failed)
        ->and($export->error)->toBe('The export could not be completed.')
        ->and($export->failed_at)->not->toBeNull()
        ->and($export->expires_at->isFuture())->toBeTrue()
        ->and(Storage::disk('local')->exists('transaction_exports/1/transactions-export-1.csv'))->toBeFalse();
});

it('shows export progress and completion metadata', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['view']);

    $queued = TransactionExport::factory()->for($user)->create([
        'total_rows' => 4,
        'processed_rows' => 1,
    ]);

    $this->getJson("/api/v1/transactions/exports/{$queued->id}")
        ->assertOk()
        ->assertHeader('Retry-After', '3')
        ->assertJsonPath('status', 'queued')
        ->assertJsonPath('progress.percentage', 25)
        ->assertJsonPath('result', null);

    $completed = TransactionExport::factory()->for($user)->completed()->create([
        'file_path' => 'transaction_exports/2/transactions-export-2.csv',
    ]);

    $response = $this->getJson("/api/v1/transactions/exports/{$completed->id}")
        ->assertOk()
        ->assertJsonPath('status', 'completed')
        ->assertJsonPath('progress.percentage', 100)
        ->assertJsonPath('result.file_name', 'transactions-export.csv')
        ->assertJsonPath('result.size_bytes', 10)
        ->assertJsonPath('result.successful_rows', 1)
        ->assertJsonPath('links.download.href', "http://127.0.0.1:8000/api/v1/transactions/exports/{$completed->id}/download");

    expect($response->headers->has('Retry-After'))->toBeFalse();
    expect($response->json('result.download_url'))->toContain("/api/v1/transactions/exports/{$completed->id}/file");
    expect($response->json('result.download_url'))->toContain('signature=');

    $expired = TransactionExport::factory()->for($user)->expired()->create([
        'file_path' => 'transaction_exports/3/transactions-export-3.csv',
    ]);

    $this->getJson("/api/v1/transactions/exports/{$expired->id}")
        ->assertOk()
        ->assertJsonPath('status', 'expired')
        ->assertJsonPath('result', null)
        ->assertJsonMissingPath('links.download');
});

it('returns a problem response for a failed export', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['view']);
    $export = TransactionExport::factory()->for($user)->failed()->create();

    $this->getJson("/api/v1/transactions/exports/{$export->id}")
        ->assertOk()
        ->assertJsonPath('status', 'failed')
        ->assertJsonPath('error.type', '/problems/export-failed')
        ->assertJsonPath('error.title', 'Export failed')
        ->assertJsonPath('result', null);
});

it('downloads a completed export with an authenticated token', function () {
    $user = User::factory()->create();
    $export = TransactionExport::factory()->for($user)->completed()->create([
        'columns' => ['id', 'title'],
        'file_path' => 'transaction_exports/1/transactions-export-1.csv',
    ]);
    Storage::disk('local')->put($export->file_path, "id,title\n1,Lunch\n");

    Sanctum::actingAs($user, ['view']);

    $response = $this->get("/api/v1/transactions/exports/{$export->id}/download");

    $response->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
        ->assertHeader('Content-Disposition', 'attachment; filename=transactions-export.csv')
        ->assertHeader('Cache-Control', 'no-store, private');

    expect($response->streamedContent())->toBe("id,title\n1,Lunch\n");
});

it('downloads a completed export with a signed URL without authentication', function () {
    $user = User::factory()->create();
    $export = TransactionExport::factory()->for($user)->completed()->create([
        'file_path' => 'transaction_exports/1/transactions-export-1.csv',
    ]);
    Storage::disk('local')->put($export->file_path, "id,title\n1,Lunch\n");

    $url = URL::temporarySignedRoute(
        'api.v1.transactions.exports.file',
        now()->addMinutes(15),
        ['export' => $export->id],
    );

    $response = $this->get($url);

    $response->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private');
    expect($response->streamedContent())->toBe("id,title\n1,Lunch\n");

    $this->get("/api/v1/transactions/exports/{$export->id}/file?expires=9999999999&signature=invalid")
        ->assertForbidden()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('type', '/problems/invalid-signature')
        ->assertJsonPath('title', 'Invalid signature');

    $expiredUrl = URL::temporarySignedRoute(
        'api.v1.transactions.exports.file',
        now()->subMinute(),
        ['export' => $export->id],
    );
    $this->get($expiredUrl)->assertForbidden()->assertJsonPath('type', '/problems/invalid-signature');
});

it('returns conflict and gone problems when exporting is not downloadable', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['view']);

    $queued = TransactionExport::factory()->for($user)->create();
    $this->getJson("/api/v1/transactions/exports/{$queued->id}/download")
        ->assertStatus(409)
        ->assertHeader('Retry-After', '3')
        ->assertJsonPath('type', '/problems/export-not-ready');

    $failed = TransactionExport::factory()->for($user)->failed()->create();
    $this->getJson("/api/v1/transactions/exports/{$failed->id}/download")
        ->assertStatus(409)
        ->assertJsonPath('type', '/problems/export-failed');

    $expired = TransactionExport::factory()->for($user)->expired()->create();
    $this->getJson("/api/v1/transactions/exports/{$expired->id}/download")
        ->assertStatus(410)
        ->assertJsonPath('type', '/problems/export-expired')
        ->assertJsonPath('detail', 'The export file has expired and is no longer available.');

    $missing = TransactionExport::factory()->for($user)->completed()->create([
        'file_path' => 'transaction_exports/missing/file.csv',
    ]);
    $this->getJson("/api/v1/transactions/exports/{$missing->id}/download")
        ->assertStatus(410)
        ->assertJsonPath('type', '/problems/export-expired')
        ->assertJsonPath('detail', 'The export file is no longer available.');
});

it('prunes expired exports and deletes their stored files', function () {
    $user = User::factory()->create();
    $expired = TransactionExport::factory()->for($user)->expired()->create();
    $expiredPath = "transaction_exports/{$expired->id}/transactions-export-{$expired->id}.csv";
    $expired->update(['file_path' => $expiredPath]);
    Storage::disk('local')->put($expiredPath, 'data');
    $active = TransactionExport::factory()->for($user)->completed()->create();

    Artisan::call('model:prune', ['--model' => [TransactionExport::class]]);

    expect(TransactionExport::query()->find($expired->id))->toBeNull()
        ->and(Storage::disk('local')->exists($expiredPath))->toBeFalse()
        ->and(Storage::disk('local')->exists("transaction_exports/{$expired->id}"))->toBeFalse()
        ->and(TransactionExport::query()->find($active->id))->not->toBeNull();
});

it('throttles export creation per user', function () {
    Queue::fake();

    $user = User::factory()->create();
    Sanctum::actingAs($user, ['view']);

    for ($i = 0; $i < 10; $i++) {
        $this->postJson('/api/v1/transactions/exports', ['format' => 'csv'])->assertStatus(202);
    }

    $this->postJson('/api/v1/transactions/exports', ['format' => 'csv'])
        ->assertStatus(429)
        ->assertJsonPath('type', '/problems/too-many-requests');
});
