<?php

use App\Enums\CatalogEnrichmentTrigger;
use App\Enums\SupplierCatalogExportStatus;
use App\Models\CatalogEnrichment;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\Supplier;
use App\Models\SupplierCatalogExport;
use App\Models\SupplierOffer;
use App\Models\User;
use App\Services\CatalogImport\ImportBatchSchema;
use App\Services\CatalogImport\SupplierBatchExporter;
use App\Services\Telegram\Scanner\ScannerSessionStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->storagePath = storage_path('framework/testing/telegram-'.uniqid());
    config([
        'telegram.scanner.api_id' => 12345,
        'telegram.scanner.api_hash' => 'secret-api-hash',
        'telegram.scanner.node_bin' => PHP_BINARY,
        'telegram.scanner.script' => base_path('artisan'),
        'telegram.scanner.storage_path' => $this->storagePath,
    ]);
    app(ScannerSessionStore::class)->saveSession('stored-session');
    Http::fake();
    $this->admin = User::factory()->create(['is_admin' => true]);
});

afterEach(fn () => File::deleteDirectory($this->storagePath));

/**
 * A supplier whose bot opens one message per item, keyed by the button that
 * opened it.
 */
function buttonKeyedSupplier(): Supplier
{
    return Supplier::factory()->create([
        'name' => 'Example Shop',
        'scan_enabled' => false,
        'telegram_bot_username' => '@example_shop_bot',
        'scan_recipe' => ['extract' => ['scope' => 'message', 'pattern' => 'Price:\s*(?<price>[\d.]+)', 'key' => 'button']],
    ]);
}

function supplierBotLists(string $name, string $price, string $buttonData, bool $truncated = false): void
{
    Process::fake(['*' => Process::result(output: (string) json_encode([
        'type' => 'result',
        'messages' => [['id' => 1, 'text' => "{$name}\nPrice: {$price}", 'buttons' => [], 'source_button' => ['text' => $name, 'data' => $buttonData]]],
        'truncated' => $truncated,
    ]))]);
}

/**
 * @param  array<string, mixed>  $file
 */
function jsonUpload(array $file): UploadedFile
{
    return UploadedFile::fake()->createWithContent('enriched.json', (string) json_encode($file));
}

it('exports a supplier catalog through the scheduler and downloads it with keys untouched', function () {
    $supplier = buttonKeyedSupplier();
    supplierBotLists('Netflix Premium', '3', 'cHJvZHVjdDo0Mg==');

    $this->actingAs($this->admin)
        ->post(route('admin.imports.exports.store'), ['supplier_id' => $supplier->id, 'partial' => true])
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');
    Process::assertNothingRan();

    $this->artisan('suppliers:scan', ['--due' => true])->assertSuccessful();

    $export = SupplierCatalogExport::query()->sole();
    expect($export->status)->toBe(SupplierCatalogExportStatus::Ready)
        ->and(SupplierOffer::query()->count())->toBe(0)
        ->and(ImportBatch::query()->count())->toBe(0)
        ->and($supplier->refresh()->last_scanned_at)->toBeNull();

    $response = $this->actingAs($this->admin)->get(route('admin.imports.exports.download', $export));

    $response->assertOk()->assertDownload('example-shop-batch-'.$export->read_at->format('Ymd-His').'.json');
    expect(json_decode($response->streamedContent(), true))->toBe([
        'schema_version' => 1,
        'full_catalog' => false,
        'categories' => [],
        'items' => [[
            'key' => 'btn:cHJvZHVjdDo0Mg==',
            'name' => 'Netflix Premium',
            'cost_credits' => '3.00000000',
            'in_stock' => true,
            'supplier_description' => null,
            'product' => ['title' => 'Netflix Premium', 'type' => 'digital', 'description' => ImportBatchSchema::DESCRIPTION_PLACEHOLDER],
            'variant' => ['name' => 'Netflix Premium', 'details' => null, 'hidden_description' => null],
            'guide' => null,
        ]],
    ]);
});

it('marks a full-catalog export partial when the scan could not read the whole bot', function () {
    $supplier = buttonKeyedSupplier();
    supplierBotLists('Netflix Premium', '3', 'cHJvZHVjdDo0Mg==', truncated: true);
    SupplierCatalogExport::factory()->for($supplier)->create(['full_catalog' => true]);

    $this->artisan('suppliers:scan', ['--due' => true])->assertSuccessful();

    $export = SupplierCatalogExport::query()->sole();
    $response = $this->actingAs($this->admin)->get(route('admin.imports.exports.download', $export));
    expect($export->status)->toBe(SupplierCatalogExportStatus::Ready)
        ->and($export->items_full_catalog)->toBeFalse()
        ->and(json_decode($response->streamedContent(), true)['full_catalog'])->toBeFalse();
});

it('exports each product page whole, with its full name, from a listing that cuts names short', function () {
    $supplier = Supplier::factory()->create([
        'name' => 'Example Shop',
        'telegram_bot_username' => '@example_shop_bot',
        'scan_recipe' => [
            'details' => ['button' => 'pts$', 'back' => 'Back', 'pattern' => '📦\s*(?<name>[^\n]+).*?📝\s*(?:Description:)?\s*(?<description>.+?)\s*💵'],
            'extract' => ['scope' => 'buttons', 'pattern' => '^(?<name>.+?)\s+—\s+(?<price>[\d.]+)\s*pts$', 'key' => 'button', 'key_pattern' => '^product:view:(\w+)'],
        ],
    ]);
    $button = ['text' => 'Chatgpt plus 1 month full wa… — 6.5 pts', 'data' => base64_encode('product:view:abc123:0')];
    Process::fake(['*' => Process::result(output: (string) json_encode([
        'type' => 'result',
        'messages' => [
            ['id' => 1, 'text' => 'Products', 'buttons' => [[$button]], 'source_button' => null],
            ['id' => 2, 'details' => true, 'buttons' => [], 'source_button' => $button, 'text' => "📦 Chatgpt plus 1 month full warranty\n\n📝  Description:\nChatGPT Plus 1 Month\nFormat: Email|Password|2FA\n\nLogin instructions 1️⃣ Go to chatgpt.com\n━━━━━━━━━━━━━━━━\n *PRODUCT NOTICE*\nNo warranty for customer errors.\n\n💵 Price: 6.5 USDT\n📊 Available: 2 units"],
        ],
        'truncated' => false,
    ]))]);
    SupplierCatalogExport::factory()->for($supplier)->create();

    $this->artisan('suppliers:scan', ['--due' => true])->assertSuccessful();

    Process::assertRan(fn ($process) => json_decode((string) $process->input, true)['with_details'] === true
        && $process->timeout === config('telegram.scanner.details_timeout_seconds'));
    $response = $this->actingAs($this->admin)->get(route('admin.imports.exports.download', SupplierCatalogExport::query()->sole()));
    $item = json_decode($response->streamedContent(), true)['items'][0];
    expect($item['key'])->toBe('btn:abc123')
        ->and($item['name'])->toBe('Chatgpt plus 1 month full wa…')
        ->and($item['product']['title'])->toBe('Chatgpt plus 1 month full warranty')
        ->and($item['supplier_description'])->toBe("ChatGPT Plus 1 Month\nFormat: Email|Password|2FA\n\nLogin instructions 1️⃣ Go to chatgpt.com\n━━━━━━━━━━━━━━━━\n*PRODUCT NOTICE*\nNo warranty for customer errors.");
});

it('times each export so the next one can show its progress, and says when it starts', function () {
    $this->travelTo(Carbon::parse('2026-12-08 10:02:00'));
    $supplier = buttonKeyedSupplier();
    Process::fake(['*' => function () {
        // The bot takes 75 seconds to read.
        test()->travel(75)->seconds();

        return Process::result(output: (string) json_encode([
            'type' => 'result',
            'messages' => [['id' => 1, 'text' => "Netflix Premium\nPrice: 3", 'buttons' => [], 'source_button' => ['text' => 'Netflix Premium', 'data' => 'cHJvZHVjdDo0Mg==']]],
            'truncated' => false,
        ]));
    }]);
    $this->actingAs($this->admin)->post(route('admin.imports.exports.store'), ['supplier_id' => $supplier->id]);
    $this->artisan('suppliers:scan', ['--due' => true])->assertSuccessful();

    $this->actingAs($this->admin)->post(route('admin.imports.exports.store'), ['supplier_id' => $supplier->id]);

    $this->actingAs($this->admin)->get(route('admin.imports.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('exports.0.status', 'pending')
            ->where('exports.0.expected_seconds', 75)
            ->where('exports.0.starts_at', '2026-12-08T10:05:00+00:00'));
});

it('records why an export failed and keeps the last good file downloadable', function () {
    $supplier = buttonKeyedSupplier();
    Process::fake(['*' => Process::result(output: (string) json_encode(['type' => 'error', 'code' => 'BOT_SILENT', 'message' => 'The bot did not answer.']))]);
    $export = SupplierCatalogExport::factory()->for($supplier)
        ->ready([['key' => 'btn:abc', 'name' => 'Netflix', 'cost_credits' => '3', 'in_stock' => true]])
        ->create(['status' => SupplierCatalogExportStatus::Pending]);

    $this->artisan('suppliers:scan', ['--due' => true])->assertSuccessful();

    $export->refresh();
    expect($export->status)->toBe(SupplierCatalogExportStatus::Failed)
        ->and($export->error)->toStartWith('BOT_SILENT')
        ->and($supplier->refresh()->last_scan_error)->toBeNull();
    $response = $this->actingAs($this->admin)->get(route('admin.imports.exports.download', $export))->assertOk();
    expect(json_decode($response->streamedContent(), true)['items'][0]['key'])->toBe('btn:abc');
});

it('has no file to download before a scan succeeds', function () {
    $export = SupplierCatalogExport::factory()->for(buttonKeyedSupplier())->create();

    $this->actingAs($this->admin)->get(route('admin.imports.exports.download', $export))->assertConflict();
});

it('pauses the supplier when an export scan hits a flood wait, and waits out the pause', function () {
    $supplier = buttonKeyedSupplier();
    Process::fake(['*' => Process::result(output: (string) json_encode(['type' => 'error', 'code' => 'FLOOD_WAIT', 'message' => 'Wait 120 seconds.', 'seconds' => 120]))]);
    $export = SupplierCatalogExport::factory()->for($supplier)->create();

    $this->artisan('suppliers:scan', ['--due' => true])->assertSuccessful();

    expect($supplier->refresh()->scan_paused_until?->isFuture())->toBeTrue()
        ->and($supplier->last_scan_error)->toBeNull();

    $export->refresh()->update(['status' => SupplierCatalogExportStatus::Pending]);
    $this->artisan('suppliers:scan', ['--due' => true])->assertSuccessful();

    expect($export->refresh()->status)->toBe(SupplierCatalogExportStatus::Pending);
    Process::assertRanTimes(fn () => true, 1);
});

it('switches scanning off when an export scan finds the session expired', function () {
    Process::fake(['*' => Process::result(output: (string) json_encode(['type' => 'error', 'code' => 'SESSION_INVALID', 'message' => 'Session expired.']))]);
    SupplierCatalogExport::factory()->for(buttonKeyedSupplier())->create();

    $this->artisan('suppliers:scan', ['--due' => true])->assertSuccessful();

    expect(app(ScannerSessionStore::class)->disabledReason())->not->toBeNull();
});

it('refuses an export for a supplier without a scan recipe', function () {
    $supplier = Supplier::factory()->create();

    $this->actingAs($this->admin)
        ->post(route('admin.imports.exports.store'), ['supplier_id' => $supplier->id])
        ->assertSessionHas('inertia.flash_data.toast', ['type' => 'error', 'message' => 'Set the bot username and a scan recipe on the supplier page first.']);

    expect(SupplierCatalogExport::query()->count())->toBe(0);
});

it('refuses a second export while one is scanning, until that scan is stale', function () {
    $supplier = buttonKeyedSupplier();
    $export = SupplierCatalogExport::factory()->for($supplier)->create(['status' => SupplierCatalogExportStatus::Running, 'started_at' => now()]);

    $this->actingAs($this->admin)
        ->post(route('admin.imports.exports.store'), ['supplier_id' => $supplier->id])
        ->assertSessionHas('inertia.flash_data.toast.type', 'error');

    $this->travel(SupplierBatchExporter::STALE_AFTER_MINUTES + 1)->minutes();
    $this->actingAs($this->admin)
        ->post(route('admin.imports.exports.store'), ['supplier_id' => $supplier->id])
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    expect($export->refresh()->status)->toBe(SupplierCatalogExportStatus::Pending);
});

it('shows each supplier export on the imports page', function () {
    $export = SupplierCatalogExport::factory()->for(buttonKeyedSupplier())->ready([
        ['key' => 'btn:a', 'name' => 'A', 'cost_credits' => '1', 'in_stock' => true],
        ['key' => 'btn:b', 'name' => 'B', 'cost_credits' => '1', 'in_stock' => false],
    ])->create();

    $this->actingAs($this->admin)->get(route('admin.imports.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('exports.0.id', $export->id)
            ->where('exports.0.status', 'ready')
            ->where('exports.0.file.items_count', 2)
            ->where('exports.0.file.in_stock_count', 1)
            ->where('exports.0.file.download_name', $export->downloadName())
            ->where('suppliers.0.is_scannable', true));
});

it('downloads the category list ordered by slug', function () {
    Category::factory()->create(['name' => 'Streaming', 'slug' => 'streaming', 'type' => 'digital']);
    Category::factory()->create(['name' => 'Gadgets', 'slug' => 'gadgets', 'type' => null]);

    $this->actingAs($this->admin)->get(route('admin.imports.categories'))
        ->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename="categories.json"')
        ->assertExactJson([
            ['slug' => 'gadgets', 'name' => 'Gadgets', 'type' => null],
            ['slug' => 'streaming', 'name' => 'Streaming', 'type' => 'digital'],
        ]);
});

it('reports every problem in a file by item without creating a batch', function () {
    $file = jsonUpload([
        'schema_version' => 1,
        'items' => [
            ['key' => 'btn:ok', 'name' => 'Fine', 'cost_credits' => '1', 'in_stock' => true, 'product' => ['title' => 'Fine', 'description' => 'One paragraph.'], 'variant' => ['name' => 'Fine']],
            ['key' => 'btn:todo', 'name' => 'Untouched', 'cost_credits' => '1', 'in_stock' => true, 'product' => ['title' => 'Untouched', 'description' => ImportBatchSchema::DESCRIPTION_PLACEHOLDER], 'variant' => ['name' => 'Untouched']],
        ],
    ]);

    $this->actingAs($this->admin)
        ->post(route('admin.imports.check'), ['file' => $file])
        ->assertOk()
        ->assertExactJson([
            'passed' => false,
            'items_count' => 2,
            'errors' => [[
                'item' => 2,
                'key' => 'btn:todo',
                'name' => 'Untouched',
                'messages' => ["Item 2: product.description still holds the export's TODO. Write the paragraph for the product page."],
            ]],
            'warnings' => [],
        ]);

    expect(ImportBatch::query()->count())->toBe(0);
});

it('warns about keys the supplier is not known to list', function () {
    $supplier = buttonKeyedSupplier();
    SupplierCatalogExport::factory()->for($supplier)->ready([['key' => 'btn:abc', 'name' => 'Netflix', 'cost_credits' => '3', 'in_stock' => true]])->create();
    $item = fn (string $key): array => ['key' => $key, 'name' => 'Netflix', 'cost_credits' => '3', 'in_stock' => true, 'product' => ['title' => 'Netflix', 'description' => 'Stream films.'], 'variant' => ['name' => 'Netflix - 1M']];

    $this->actingAs($this->admin)
        ->post(route('admin.imports.check'), ['supplier_id' => $supplier->id, 'file' => jsonUpload(['schema_version' => 1, 'items' => [$item('btn:abc'), $item('netflix')]])])
        ->assertOk()
        ->assertJsonPath('passed', true)
        ->assertJsonPath('warnings', ['1 key Example Shop is not known to list: item 2 (netflix). Keys must stay exactly as exported, or the item arrives as new instead of matching what is already there.']);
});

it('refuses a check of a file that is not JSON', function () {
    $this->actingAs($this->admin)
        ->postJson(route('admin.imports.check'), ['file' => UploadedFile::fake()->createWithContent('batch.json', 'not json')])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['file' => 'The file is not valid JSON.']);
});

it('refuses an exported file whose TODOs were never filled in', function () {
    $path = storage_path('framework/testing/untouched-'.uniqid().'.json');
    $supplier = buttonKeyedSupplier();
    supplierBotLists('Netflix Premium', '3', 'cHJvZHVjdDo0Mg==');

    $this->artisan('suppliers:export-batch', ['supplier' => $supplier->id, 'output' => $path])->assertSuccessful();
    $this->artisan('suppliers:validate-batch', ['file' => $path])
        ->expectsOutputToContain("Item 1: product.description still holds the export's TODO.")
        ->assertFailed();

    File::delete($path);
});

it('keeps the round-trip tools to admins', function () {
    $user = User::factory()->create(['is_admin' => false]);
    $export = SupplierCatalogExport::factory()->ready([])->create();

    $this->actingAs($user)->post(route('admin.imports.exports.store'), ['supplier_id' => $export->supplier_id])->assertForbidden();
    $this->actingAs($user)->get(route('admin.imports.exports.download', $export))->assertForbidden();
    $this->actingAs($user)->get(route('admin.imports.categories'))->assertForbidden();
    $this->actingAs($user)->post(route('admin.imports.check'), ['file' => jsonUpload([])])->assertForbidden();
});

it('puts an export back in the queue while another run holds the scanner account', function () {
    $supplier = buttonKeyedSupplier();
    supplierBotLists('Netflix Premium', '3', 'cHJvZHVjdDo0Mg==');
    $export = SupplierCatalogExport::factory()->for($supplier)->create();
    $held = app(ScannerSessionStore::class)->lock();

    $this->artisan('suppliers:scan', ['--due' => true])->assertSuccessful();

    Process::assertNothingRan();
    expect($export->refresh()->status)->toBe(SupplierCatalogExportStatus::Pending)
        ->and($export->error)->toBeNull();

    flock($held, LOCK_UN);
    $this->artisan('suppliers:scan', ['--due' => true])->assertSuccessful();

    expect($export->refresh()->status)->toBe(SupplierCatalogExportStatus::Ready);
});

it('enriches a finished export with AI on its own when AI is set up', function () {
    config(['ai.providers.anthropic.key' => 'test-key', 'enrichment.enabled' => true]);
    $supplier = buttonKeyedSupplier();
    supplierBotLists('Netflix Premium', '3', 'cHJvZHVjdDo0Mg==');
    SupplierCatalogExport::factory()->for($supplier)->create(['full_catalog' => true, 'requested_by' => $this->admin->id]);

    $this->artisan('suppliers:scan', ['--due' => true])->assertSuccessful();

    $run = CatalogEnrichment::query()->sole();
    expect($run->trigger)->toBe(CatalogEnrichmentTrigger::Export)
        ->and($run->isOfExport())->toBeTrue()
        ->and($run->requested_by)->toBe($this->admin->id)
        ->and($run->items_total)->toBe(1);
});

it('asks the AI for a proposal when a scan finds a new item', function () {
    config(['ai.providers.anthropic.key' => 'test-key', 'enrichment.enabled' => true]);
    $supplier = buttonKeyedSupplier();
    supplierBotLists('Netflix Premium', '3', 'cHJvZHVjdDo0Mg==');

    $this->artisan('suppliers:scan', ['supplier' => $supplier->id])->assertSuccessful();

    $run = CatalogEnrichment::query()->sole();
    expect(ImportBatch::query()->count())->toBe(1)
        ->and($run->trigger)->toBe(CatalogEnrichmentTrigger::NewItems)
        ->and(array_column($run->items, 'key'))->toBe(['btn:cHJvZHVjdDo0Mg==']);
});
