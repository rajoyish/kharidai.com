<?php

use App\Ai\Agents\SupplierCatalogEnricher;
use App\Enums\CatalogEnrichmentStatus;
use App\Enums\CatalogEnrichmentTrigger;
use App\Enums\ImportBatchSource;
use App\Enums\ImportBatchStatus;
use App\Enums\ImportItemDecision;
use App\Models\CatalogEnrichment;
use App\Models\ImportBatch;
use App\Models\ImportBatchItem;
use App\Models\Product;
use App\Models\ProductGuide;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\SupplierCatalogExport;
use App\Models\SupplierOffer;
use App\Models\User;
use App\Services\CatalogImport\CatalogEnricher;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Ai\Prompts\AgentPrompt;

const ENRICHMENT_TEST_KEY = 'sk-test-enrichment-secret-key';

beforeEach(function () {
    $this->admin = User::factory()->create(['is_admin' => true]);
    config([
        'ai.providers.anthropic.key' => ENRICHMENT_TEST_KEY,
        'enrichment.enabled' => true,
        'enrichment.items_per_request' => 2,
        'telegram.bot.enabled' => true,
        'telegram.bot.token' => 'bot-token',
        'telegram.bot.webhook_secret' => 'hook-secret',
        'telegram.bot.webhook_path_token' => 'path-token',
        'telegram.admin.telegram_id' => 111,
        'telegram.admin.website_user_id' => $this->admin->id,
    ]);
});

/**
 * A supplier with an exported catalog of the given items.
 *
 * @param  list<array{key: string, name: string, cost_credits: string, in_stock: bool, supplier_description?: string|null}>  $items
 */
function exportedSupplier(array $items): Supplier
{
    $supplier = Supplier::factory()->create(['name' => 'Example Shop']);
    SupplierCatalogExport::factory()->for($supplier)->ready($items)->create();

    return $supplier;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function exportedItem(string $key, string $name, array $overrides = []): array
{
    return ['key' => $key, 'name' => $name, 'cost_credits' => '2.5', 'in_stock' => true, 'supplier_description' => "{$name}\nFormat: Mail | Pass\nWarranty 30 day", ...$overrides];
}

/**
 * One item as the model answers it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function modelItem(string $key, string $title, string $variant, array $overrides = []): array
{
    return array_replace_recursive([
        'key' => $key,
        'decision' => 'new_product',
        'target' => null,
        'target_id' => null,
        'note' => null,
        'product' => [
            'title' => $title,
            'type' => 'digital',
            'description' => "{$title} gives you premium features on your own account.",
            'seo_title' => "{$title} in Nepal - Premium Features",
            'seo_description' => "Buy {$title} in Nepal with fast delivery and support from a local store you can reach any day of the week for help.",
            'category_slugs' => [],
        ],
        'variant' => [
            'name' => $variant,
            'validity_months' => 1,
            'details' => null,
            'hidden_description' => "You receive the account email and password.\n\nWarranty covers 30 days from delivery.",
        ],
        'guide' => null,
    ], $overrides);
}

function fakeTelegram(): void
{
    Http::preventStrayRequests();
    Http::fake([telegramHost() => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
}

/**
 * The admin bot's API host under test, as phpunit.xml configures it.
 */
function telegramHost(): string
{
    return parse_url((string) config('telegram.bot.api_url'), PHP_URL_HOST).'/*';
}

function telegramSaid(string $text): bool
{
    return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage') && str_contains((string) $request['text'], $text))->isNotEmpty();
}

it('queues an AI enrichment of the supplier\'s latest export', function () {
    fakeTelegram();
    $supplier = exportedSupplier([exportedItem('btn:1', 'NETFLIX 1M')]);

    $this->actingAs($this->admin)
        ->post(route('admin.imports.enrichments.store'), ['supplier_id' => $supplier->id])
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    $enrichment = CatalogEnrichment::query()->sole();
    expect($enrichment->status)->toBe(CatalogEnrichmentStatus::Pending)
        ->and($enrichment->items_total)->toBe(1)
        ->and($enrichment->requested_by)->toBe($this->admin->id)
        ->and(telegramSaid('AI enrichment queued'))->toBeTrue();
});

it('refuses to queue when AI is not configured, leaving the manual steps as the only route', function () {
    config(['ai.providers.anthropic.key' => null]);
    $supplier = exportedSupplier([exportedItem('btn:1', 'NETFLIX 1M')]);

    $this->actingAs($this->admin)
        ->post(route('admin.imports.enrichments.store'), ['supplier_id' => $supplier->id])
        ->assertSessionHas('inertia.flash_data.toast.type', 'error');

    expect(CatalogEnrichment::query()->count())->toBe(0);

    $this->actingAs($this->admin)->get(route('admin.imports.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('aiEnrichment.blocked_reason', fn (?string $reason): bool => str_contains((string) $reason, 'not set up')));
});

it('refuses to queue a supplier that has no exported file yet', function () {
    $supplier = Supplier::factory()->create();

    $this->actingAs($this->admin)
        ->post(route('admin.imports.enrichments.store'), ['supplier_id' => $supplier->id])
        ->assertSessionHas('inertia.flash_data.toast.message', 'Export this supplier\'s catalog first (step 1).');

    expect(CatalogEnrichment::query()->count())->toBe(0);
});

it('lets only admins queue an enrichment', function () {
    $supplier = exportedSupplier([exportedItem('btn:1', 'NETFLIX 1M')]);

    $this->actingAs(User::factory()->create())
        ->post(route('admin.imports.enrichments.store'), ['supplier_id' => $supplier->id])
        ->assertForbidden();
});

it('enriches in chunks, keeps supplier fields as exported and makes plans of one product consistent', function () {
    fakeTelegram();
    $supplier = exportedSupplier([
        exportedItem('btn:cHJvZHVjdDo0Mg==', 'NETFLIX 1M'),
        exportedItem('btn:cHJvZHVjdDo0Mw==', 'NETFLIX 3M'),
        exportedItem('name:spotify 1 month', 'SPOTIFY 1 MONTH'),
    ]);
    CatalogEnrichment::factory()->for($supplier)->create();

    SupplierCatalogEnricher::fake([
        ['items' => [
            modelItem('btn:cHJvZHVjdDo0Mg==', 'Netflix Premium', 'Netflix Premium - 1M', [
                'guide' => ['title' => 'How to activate', 'content' => '1. Log in with the account sent to you.'],
            ]),
            modelItem('btn:cHJvZHVjdDo0Mw==', 'Netflix Premium', 'Netflix Premium - 3M', [
                'decision' => 'new_variant',
                'product' => ['description' => 'A different description the model wrote for the second plan.'],
                'variant' => ['validity_months' => 3],
                'guide' => ['title' => 'How to activate', 'content' => 'A second copy of the guide.'],
            ]),
            // Not an item of this chunk: never enters the file.
            modelItem('name:invented', 'Invented', 'Invented - 1M'),
        ], 'categories' => []],
        ['items' => [
            modelItem('name:spotify 1 month', 'Spotify Premium', 'Spotify Premium - 1M', [
                'product' => ['category_slugs' => ['music-streaming']],
            ]),
        ], 'categories' => [
            ['name' => 'Music Streaming', 'type' => 'digital'],
            ['name' => 'Unused Category', 'type' => 'digital'],
        ]],
    ])->preventStrayPrompts();

    $this->artisan('suppliers:enrich-batch')->assertSuccessful();

    $enrichment = CatalogEnrichment::query()->sole();
    $items = $enrichment->result['items'];

    expect($enrichment->status)->toBe(CatalogEnrichmentStatus::Ready)
        ->and($enrichment->passedCheck())->toBeTrue()
        ->and($enrichment->requests_count)->toBe(2)
        ->and(array_column($items, 'key'))->toBe(['btn:cHJvZHVjdDo0Mg==', 'btn:cHJvZHVjdDo0Mw==', 'name:spotify 1 month'])
        ->and(array_column($items, 'name'))->toBe(['NETFLIX 1M', 'NETFLIX 3M', 'SPOTIFY 1 MONTH'])
        ->and($items[1]['product']['description'])->toBe($items[0]['product']['description'])
        ->and($items[1]['variant']['validity_months'])->toBe(3)
        ->and($items[0]['guide'])->not->toBeNull()
        ->and($items[1]['guide'])->toBeNull()
        ->and($enrichment->result['categories'])->toBe([['name' => 'Music Streaming', 'type' => 'digital']])
        ->and(array_column($enrichment->review_plan, 'decision'))->toBe(['new_product', 'new_variant', 'new_product'])
        ->and(telegramSaid('AI enrichment started'))->toBeTrue()
        ->and(telegramSaid('AI enrichment ready'))->toBeTrue();

    SupplierCatalogEnricher::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('btn:cHJvZHVjdDo0Mg==') && $prompt->contains('Format: Mail | Pass'));
});

it('never adds a guide to a product that already has one', function () {
    fakeTelegram();
    $product = Product::factory()->create(['title' => 'Netflix Premium']);
    ProductGuide::factory()->for($product)->create();
    $supplier = exportedSupplier([exportedItem('btn:1', 'NETFLIX 1M')]);
    CatalogEnrichment::factory()->for($supplier)->create();

    SupplierCatalogEnricher::fake([['items' => [
        modelItem('btn:1', 'Netflix Premium', 'Netflix Premium - 1M', [
            'decision' => 'new_variant',
            'guide' => ['title' => 'How to activate', 'content' => '1. Log in.'],
        ]),
    ], 'categories' => []]]);

    $this->artisan('suppliers:enrich-batch')->assertSuccessful();

    expect(CatalogEnrichment::query()->sole()->result['items'][0]['guide'])->toBeNull();
});

it('sends items the upload check refused back once with its messages', function () {
    fakeTelegram();
    $supplier = exportedSupplier([exportedItem('btn:1', 'NETFLIX 1M')]);
    CatalogEnrichment::factory()->for($supplier)->create();

    SupplierCatalogEnricher::fake([
        ['items' => [modelItem('btn:1', 'Netflix Premium', 'Netflix Premium - 1M', ['product' => ['description' => 'TODO: write this']])], 'categories' => []],
        ['items' => [modelItem('btn:1', 'Netflix Premium', 'Netflix Premium - 1M')], 'categories' => []],
    ]);

    $this->artisan('suppliers:enrich-batch')->assertSuccessful();

    $enrichment = CatalogEnrichment::query()->sole();
    expect($enrichment->passedCheck())->toBeTrue()
        ->and($enrichment->requests_count)->toBe(2)
        ->and(telegramSaid('Rewrote 1 item the upload check refused'))->toBeTrue();

    SupplierCatalogEnricher::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('upload_check_refused') && $prompt->contains('still holds the export'));
});

it('fails the run, keeps the previous file and alerts the admin when the model keeps leaving items out', function () {
    fakeTelegram();
    $supplier = exportedSupplier([exportedItem('btn:1', 'NETFLIX 1M'), exportedItem('btn:2', 'NETFLIX 3M')]);
    $previous = ['schema_version' => 1, 'full_catalog' => true, 'categories' => [], 'items' => []];
    CatalogEnrichment::factory()->for($supplier)->ready($previous)->create(['status' => CatalogEnrichmentStatus::Pending]);

    SupplierCatalogEnricher::fake([
        ['items' => [modelItem('btn:1', 'Netflix Premium', 'Netflix Premium - 1M')], 'categories' => []],
        ['items' => [modelItem('btn:1', 'Netflix Premium', 'Netflix Premium - 1M')], 'categories' => []],
    ]);

    $this->artisan('suppliers:enrich-batch')->assertFailed();

    $enrichment = CatalogEnrichment::query()->sole();
    expect($enrichment->status)->toBe(CatalogEnrichmentStatus::Failed)
        ->and($enrichment->error)->toBe('The model left out 1 item after 2 tries. Try again, or enrich the file locally.')
        ->and($enrichment->result)->toBe($previous)
        ->and(telegramSaid('AI enrichment failed'))->toBeTrue();
});

it('never stores or sends the API key when a provider error echoes it', function () {
    fakeTelegram();
    $supplier = exportedSupplier([exportedItem('btn:1', 'NETFLIX 1M')]);
    CatalogEnrichment::factory()->for($supplier)->create();

    SupplierCatalogEnricher::fake(fn () => throw new RuntimeException('Upstream rejected x-api-key: '.ENRICHMENT_TEST_KEY));

    $this->artisan('suppliers:enrich-batch')->assertFailed();

    $enrichment = CatalogEnrichment::query()->sole();
    expect($enrichment->error)->not->toContain(ENRICHMENT_TEST_KEY)
        ->and($enrichment->error)->toContain('[redacted]')
        ->and(Http::recorded(fn (Request $request): bool => str_contains((string) $request->body(), ENRICHMENT_TEST_KEY)))->toBeEmpty()
        ->and(telegramSaid('AI enrichment failed'))->toBeTrue();
});

it('finishes the enrichment when Telegram cannot be reached', function () {
    Http::preventStrayRequests();
    Http::fake([telegramHost() => Http::response(['ok' => false], 500)]);
    $supplier = exportedSupplier([exportedItem('btn:1', 'NETFLIX 1M')]);
    CatalogEnrichment::factory()->for($supplier)->create();

    SupplierCatalogEnricher::fake([['items' => [modelItem('btn:1', 'Netflix Premium', 'Netflix Premium - 1M')], 'categories' => []]]);

    $this->artisan('suppliers:enrich-batch')->assertSuccessful();

    expect(CatalogEnrichment::query()->sole()->status)->toBe(CatalogEnrichmentStatus::Ready);
});

it('turns a checked enrichment into a batch for review, as an upload would', function () {
    fakeTelegram();
    $supplier = exportedSupplier([exportedItem('btn:1', 'NETFLIX 1M')]);
    $file = ['schema_version' => 1, 'full_catalog' => true, 'categories' => [], 'items' => [[
        ...exportedItem('btn:1', 'NETFLIX 1M'),
        ...array_intersect_key(modelItem('btn:1', 'Netflix Premium', 'Netflix Premium - 1M'), array_flip(['product', 'variant', 'guide'])),
    ]]];
    $enrichment = CatalogEnrichment::factory()->for($supplier)->ready($file)->create();

    $response = $this->actingAs($this->admin)->post(route('admin.imports.enrichments.batch', $enrichment));

    $batch = ImportBatch::query()->sole();
    $response->assertRedirect(route('admin.imports.show', $batch));
    expect($batch->source)->toBe(ImportBatchSource::AiEnrichment)
        ->and($batch->supplier_id)->toBe($supplier->id)
        ->and($batch->items()->sole()->supplier_item_key)->toBe('btn:1');
});

it('downloads the enriched file under the local agent\'s file name', function () {
    $supplier = exportedSupplier([exportedItem('btn:1', 'NETFLIX 1M')]);
    $file = ['schema_version' => 1, 'full_catalog' => true, 'categories' => [], 'items' => []];
    $enrichment = CatalogEnrichment::factory()->for($supplier)->ready($file)->create();

    $response = $this->actingAs($this->admin)->get(route('admin.imports.enrichments.download', $enrichment));

    $response->assertOk()->assertDownload('example-shop-batch-'.$enrichment->source_read_at->format('Ymd-His').'.enriched.json');
    expect(json_decode($response->streamedContent(), true))->toBe($file);
});

/**
 * A new item waiting for review in one of the supplier's pending batches.
 *
 * @param  array<string, mixed>  $payload
 * @param  array<string, mixed>  $attributes
 */
function waitingItem(Supplier $supplier, string $key, string $name, array $payload = [], array $attributes = []): ImportBatchItem
{
    return ImportBatchItem::factory()
        ->for(ImportBatch::factory()->for($supplier), 'batch')
        ->create([
            'supplier_item_key' => $key,
            'payload' => ['name' => $name, 'cost_credits' => '2.50000000', 'in_stock' => true, ...$payload],
            ...$attributes,
        ]);
}

it('puts a checked export into a review batch with the AI decisions filled in', function () {
    fakeTelegram();
    $product = Product::factory()->create(['title' => 'ChatGPT']);
    $variant = ProductVariant::factory()->for($product)->create(['name' => 'ChatGPT Plus - 1M']);
    $supplier = exportedSupplier([
        exportedItem('btn:1', 'GPT PLUS 1M'),
        exportedItem('btn:2', 'GPT PRO 1M'),
        exportedItem('btn:3', 'SPOTIFY 1M'),
        exportedItem('btn:4', 'GPT GO 1M'),
    ]);
    CatalogEnrichment::factory()->for($supplier)->create(['trigger' => CatalogEnrichmentTrigger::Export]);

    SupplierCatalogEnricher::fake([
        ['items' => [
            modelItem('btn:1', 'ChatGPT', 'ChatGPT Plus - 1M', ['decision' => 'link', 'target_id' => $variant->id, 'note' => 'Same plan as the catalog.']),
            modelItem('btn:2', 'ChatGPT', 'ChatGPT Pro - 1M', ['decision' => 'new_variant', 'target_id' => $product->id]),
        ], 'categories' => []],
        ['items' => [
            modelItem('btn:3', 'Spotify', 'Spotify Premium - 1M'),
            // A target that does not exist is left for the admin to decide.
            modelItem('btn:4', 'ChatGPT', 'ChatGPT Go - 1M', ['decision' => 'new_variant', 'target_id' => 999999]),
        ], 'categories' => []],
    ]);

    $this->artisan('suppliers:enrich-batch')->assertSuccessful();

    $enrichment = CatalogEnrichment::query()->sole();
    $batch = ImportBatch::query()->sole();
    $items = $batch->items()->get()->keyBy('supplier_item_key');

    expect($batch->source)->toBe(ImportBatchSource::AiEnrichment)
        ->and($enrichment->import_batch_id)->toBe($batch->id)
        ->and($items['btn:1']->decision)->toBe(ImportItemDecision::Link)
        ->and($items['btn:1']->target_variant_id)->toBe($variant->id)
        ->and($items['btn:1']->payload['ai']['note'])->toBe('Same plan as the catalog.')
        ->and($items['btn:2']->decision)->toBe(ImportItemDecision::NewVariant)
        ->and($items['btn:2']->target_product_id)->toBe($product->id)
        ->and($items['btn:3']->decision)->toBe(ImportItemDecision::NewProduct)
        // The AI's target does not exist, so the item is matched by name to the catalog product.
        ->and($items['btn:4']->decision)->toBe(ImportItemDecision::NewVariant)
        ->and($items['btn:4']->target_product_id)->toBe($product->id)
        ->and($items['btn:4']->payload['ai']['decision'])->toBe('new_variant')
        ->and(telegramSaid("Batch #{$batch->id} waits for review · 4 items with a decision filled in"))->toBeTrue();
});

it('proposes listings for new items a scan left waiting, with the product page from the export, and never overrides an admin', function () {
    fakeTelegram();
    $supplier = exportedSupplier([exportedItem('btn:1', 'NETFLIX 1M'), exportedItem('btn:2', 'NETFLIX 3M')]);
    $waiting = waitingItem($supplier, 'btn:1', 'NETFLIX 1M');
    $decided = waitingItem($supplier, 'btn:2', 'NETFLIX 3M', attributes: ['decision' => ImportItemDecision::Skip]);
    waitingItem($supplier, 'btn:3', 'NETFLIX 6M', ['in_stock' => false]);
    waitingItem($supplier, 'btn:4', 'NETFLIX 12M', ['ai' => ['decision' => 'new_product']]);

    expect(app(CatalogEnricher::class)->requestNewItems($supplier))->toBeNull();

    $run = CatalogEnrichment::query()->sole();
    expect($run->trigger)->toBe(CatalogEnrichmentTrigger::NewItems)
        ->and(array_column($run->items, 'key'))->toBe(['btn:1', 'btn:2'])
        ->and($run->items[0]['supplier_description'])->toContain('Format: Mail | Pass');

    SupplierCatalogEnricher::fake([['items' => [
        modelItem('btn:1', 'Netflix', 'Netflix - 1M'),
        modelItem('btn:2', 'Netflix', 'Netflix - 3M', ['variant' => ['validity_months' => 3]]),
    ], 'categories' => []]]);

    $this->artisan('suppliers:enrich-batch')->assertSuccessful();

    expect(ImportBatch::query()->count())->toBe(4)
        ->and($waiting->refresh()->decision)->toBe(ImportItemDecision::NewProduct)
        ->and($waiting->payload['product']['title'])->toBe('Netflix')
        ->and($decided->refresh()->decision)->toBe(ImportItemDecision::Skip)
        ->and($decided->payload['ai']['decision'])->toBe('new_product');
});

it('waits before retrying items whose automatic run failed, unless the admin asks', function () {
    $supplier = Supplier::factory()->create();
    waitingItem($supplier, 'btn:1', 'NETFLIX 1M');
    CatalogEnrichment::factory()->for($supplier)->create([
        'trigger' => CatalogEnrichmentTrigger::NewItems,
        'items' => [exportedItem('btn:1', 'NETFLIX 1M')],
        'status' => CatalogEnrichmentStatus::Failed,
        'finished_at' => now(),
    ]);

    expect(app(CatalogEnricher::class)->requestNewItems($supplier))->toBe('No new items of this supplier wait for an AI proposal.');

    $this->actingAs($this->admin)
        ->post(route('admin.imports.enrichments.review-waiting'))
        ->assertSessionHas('inertia.flash_data.toast.message', 'AI review queued for 1 supplier. Decisions appear in the waiting batches as each run finishes.');

    expect(CatalogEnrichment::query()->where('status', CatalogEnrichmentStatus::Pending)->sole()->trigger)->toBe(CatalogEnrichmentTrigger::Manual);
});

it('lists only enrichment runs whose review is not over', function () {
    $supplier = exportedSupplier([exportedItem('btn:1', 'NETFLIX 1M')]);
    $file = ['schema_version' => 1, 'full_catalog' => true, 'categories' => [], 'items' => []];
    $ready = fn (array $attributes = []): CatalogEnrichment => CatalogEnrichment::factory()->for($supplier)->ready($file)->create($attributes);

    $applied = $ready(['import_batch_id' => ImportBatch::factory()->for($supplier)->create(['status' => ImportBatchStatus::Applied])->id]);
    $rejected = $ready(['import_batch_id' => ImportBatch::factory()->for($supplier)->create(['status' => ImportBatchStatus::Rejected])->id]);
    $inReview = $ready(['import_batch_id' => ImportBatch::factory()->for($supplier)->create()->id]);
    $replaced = $ready(['finished_at' => now()->subHour()]);
    $latestExport = $ready();
    waitingItem($supplier, 'btn:2', 'NETFLIX 3M');
    $scanWaiting = $ready(['trigger' => CatalogEnrichmentTrigger::NewItems, 'items' => [exportedItem('btn:2', 'NETFLIX 3M')]]);
    $scanReviewed = $ready(['trigger' => CatalogEnrichmentTrigger::NewItems, 'items' => [exportedItem('btn:9', 'NETFLIX 12M')]]);
    $running = CatalogEnrichment::factory()->for($supplier)->create(['status' => CatalogEnrichmentStatus::Running]);

    $this->actingAs($this->admin)->get(route('admin.imports.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('enrichments', fn ($runs): bool => collect($runs)->pluck('id')->sort()->values()->all()
            === collect([$inReview, $latestExport, $scanWaiting, $running])->pluck('id')->sort()->values()->all()));
});

it('lists a failed run only while it is its supplier\'s newest and not dismissed', function () {
    $failed = fn (Supplier $supplier, array $attributes = []): CatalogEnrichment => CatalogEnrichment::factory()->for($supplier)->create([
        'status' => CatalogEnrichmentStatus::Failed,
        'error' => 'The AI provider account has no credit left.',
        ...$attributes,
    ]);

    $repeating = Supplier::factory()->create();
    $failed($repeating, ['updated_at' => now()->subHours(2)]);
    $newestFailure = $failed($repeating, ['updated_at' => now()->subHour()]);

    $recovered = Supplier::factory()->create();
    $failed($recovered, ['updated_at' => now()->subHour()]);
    $retry = CatalogEnrichment::factory()->for($recovered)->create(['status' => CatalogEnrichmentStatus::Running]);

    $failed(Supplier::factory()->create(), ['dismissed_at' => now()]);

    $this->actingAs($this->admin)->get(route('admin.imports.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('enrichments', fn ($runs): bool => collect($runs)->pluck('id')->sort()->values()->all()
            === collect([$newestFailure, $retry])->pluck('id')->sort()->values()->all()));
});

it('dismisses a failed run but keeps its record for retries', function () {
    $run = CatalogEnrichment::factory()->create(['status' => CatalogEnrichmentStatus::Failed, 'error' => 'Out of credit.']);

    $this->actingAs($this->admin)
        ->post(route('admin.imports.enrichments.dismiss', $run))
        ->assertRedirect();

    expect($run->fresh()->dismissed_at)->not->toBeNull();
});

it('refuses to dismiss a run that has not failed', function () {
    $run = CatalogEnrichment::factory()->create(['status' => CatalogEnrichmentStatus::Running]);

    $this->actingAs($this->admin)
        ->post(route('admin.imports.enrichments.dismiss', $run))
        ->assertStatus(409);

    expect($run->fresh()->dismissed_at)->toBeNull();
});

it('deletes a finished run, keeps its review batch and lets no older file of the export take its place', function () {
    $supplier = exportedSupplier([exportedItem('btn:1', 'NETFLIX 1M')]);
    $file = ['schema_version' => 1, 'full_catalog' => true, 'categories' => [], 'items' => []];
    $batch = ImportBatch::factory()->for($supplier)->create();
    $replaced = CatalogEnrichment::factory()->for($supplier)->ready($file)->create(['finished_at' => now()->subHour()]);
    $run = CatalogEnrichment::factory()->for($supplier)->ready($file)->create(['import_batch_id' => $batch->id]);
    $otherSupplierRun = CatalogEnrichment::factory()->ready($file)->create(['finished_at' => now()->subHour()]);

    $this->actingAs($this->admin)
        ->delete(route('admin.imports.enrichments.destroy', $run))
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    $this->assertModelMissing($run);
    $this->assertModelMissing($replaced);
    $this->assertModelExists($batch);
    $this->assertModelExists($otherSupplierRun);
});

it('refuses to delete a run that is not finished', function (CatalogEnrichmentStatus $status) {
    $run = CatalogEnrichment::factory()->create(['status' => $status]);

    $this->actingAs($this->admin)
        ->delete(route('admin.imports.enrichments.destroy', $run))
        ->assertStatus(409);

    $this->assertModelExists($run);
})->with([CatalogEnrichmentStatus::Failed, CatalogEnrichmentStatus::Pending, CatalogEnrichmentStatus::Running]);

it('lets only admins delete an enrichment run', function () {
    $run = CatalogEnrichment::factory()->ready(['items' => []])->create();

    $this->actingAs(User::factory()->create())
        ->delete(route('admin.imports.enrichments.destroy', $run))
        ->assertForbidden();

    $this->assertModelExists($run);
});

it('leaves new items to the run of an export that is on its way', function () {
    $supplier = exportedSupplier([exportedItem('btn:1', 'NETFLIX 1M')]);
    waitingItem($supplier, 'btn:1', 'NETFLIX 1M');
    CatalogEnrichment::factory()->for($supplier)->create(['trigger' => CatalogEnrichmentTrigger::Export]);

    expect(app(CatalogEnricher::class)->requestNewItems($supplier))->toBe('This supplier\'s export is being enriched; its review batch covers these items.')
        ->and(CatalogEnrichment::query()->count())->toBe(1);
});

it('keeps the cheaper of two items of one supplier that land on the same variant', function () {
    fakeTelegram();
    $supplier = exportedSupplier([exportedItem('btn:1', 'MUSE 1B', ['cost_credits' => '0.19000000']), exportedItem('btn:2', 'MUSE AI 1 BILLION', ['cost_credits' => '0.08000000'])]);
    CatalogEnrichment::factory()->for($supplier)->create(['trigger' => CatalogEnrichmentTrigger::Export]);

    SupplierCatalogEnricher::fake([['items' => [
        modelItem('btn:1', 'Muse AI', 'Muse AI - 1B Tokens'),
        modelItem('btn:2', 'Muse AI', 'muse ai - 1b tokens'),
    ], 'categories' => []]]);

    $this->artisan('suppliers:enrich-batch')->assertSuccessful();

    $items = ImportBatch::query()->sole()->items()->get()->keyBy('supplier_item_key');
    expect($items['btn:2']->decision)->toBe(ImportItemDecision::NewProduct)
        ->and($items['btn:1']->decision)->toBe(ImportItemDecision::Skip)
        ->and($items['btn:1']->payload['consolidation']['note'])->toContain('which this supplier already offers for 0.08 credits');
});

it('sends only the supplier offers the model has a rule for, never the unlinked ones waiting as items', function () {
    fakeTelegram();
    $supplier = exportedSupplier([exportedItem('btn:new', 'NETFLIX 1M')]);
    SupplierOffer::factory()->for($supplier)->create(['supplier_item_key' => 'btn:linked']);
    SupplierOffer::factory()->for($supplier)->unlinked()->create(['supplier_item_key' => 'btn:ignored', 'ignored_at' => now()]);
    SupplierOffer::factory()->for($supplier)->unlinked()->create(['supplier_item_key' => 'btn:new']);
    CatalogEnrichment::factory()->for($supplier)->create();

    SupplierCatalogEnricher::fake([['items' => [modelItem('btn:new', 'Netflix', 'Netflix - 1M')], 'categories' => []]]);

    $this->artisan('suppliers:enrich-batch')->assertSuccessful();

    SupplierCatalogEnricher::assertPrompted(function (AgentPrompt $prompt): bool {
        $offers = json_decode(Str::after($prompt->agent->instructions(), "# The live catalog\n\n"), true)['supplier_offers'];

        return array_column($offers, 'key') === ['btn:linked', 'btn:ignored'];
    });
});

it('tells later requests only what a further plan must match of the products already written', function () {
    fakeTelegram();
    $supplier = exportedSupplier([exportedItem('btn:1', 'NETFLIX 1M'), exportedItem('btn:2', 'NETFLIX 3M'), exportedItem('btn:3', 'NETFLIX 6M')]);
    CatalogEnrichment::factory()->for($supplier)->create();

    SupplierCatalogEnricher::fake([
        ['items' => [modelItem('btn:1', 'Netflix', 'Netflix - 1M'), modelItem('btn:2', 'Netflix', 'Netflix - 3M')], 'categories' => []],
        ['items' => [modelItem('btn:3', 'Netflix', 'Netflix - 6M')], 'categories' => []],
    ]);

    $this->artisan('suppliers:enrich-batch')->assertSuccessful();

    SupplierCatalogEnricher::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('"title":"Netflix","type":"digital","category_slugs":[],"variant_names":["Netflix - 1M","Netflix - 3M"]')
        && ! $prompt->contains('Netflix in Nepal - Premium Features'));
});

it('refuses a run whose instructions alone pass the prompt limit, before sending anything', function () {
    fakeTelegram();
    config(['enrichment.max_prompt_tokens' => 100]);
    $supplier = exportedSupplier([exportedItem('btn:1', 'NETFLIX 1M')]);
    CatalogEnrichment::factory()->for($supplier)->create();
    SupplierCatalogEnricher::fake()->preventStrayPrompts();

    $this->artisan('suppliers:enrich-batch')->assertFailed();

    expect(CatalogEnrichment::query()->sole()->error)->toContain('above the limit of 100 (AI_ENRICHMENT_MAX_PROMPT_TOKENS). Nothing was sent.');
    SupplierCatalogEnricher::assertNeverPrompted();
});

it('stops a run that has used its token budget', function () {
    fakeTelegram();
    config(['enrichment.max_run_tokens' => 1000]);
    $supplier = exportedSupplier([exportedItem('btn:1', 'NETFLIX 1M')]);
    CatalogEnrichment::factory()->for($supplier)->create(['input_tokens' => 900, 'output_tokens' => 100]);
    SupplierCatalogEnricher::fake()->preventStrayPrompts();

    $this->artisan('suppliers:enrich-batch')->assertFailed();

    expect(CatalogEnrichment::query()->sole()->error)->toBe('Stopped after using 1,000 tokens, the limit for one run (AI_ENRICHMENT_MAX_RUN_TOKENS). The 0 items answered so far are kept: start the run again to carry on, or enrich the file locally.');
    SupplierCatalogEnricher::assertNeverPrompted();
});

it('keeps the answers of a run that stops and reuses them for items that still read the same', function () {
    fakeTelegram();
    $supplier = exportedSupplier([exportedItem('btn:1', 'NETFLIX 1M'), exportedItem('btn:2', 'NETFLIX 3M'), exportedItem('btn:3', 'NETFLIX 6M')]);
    CatalogEnrichment::factory()->for($supplier)->create();

    SupplierCatalogEnricher::fake([
        ['items' => [modelItem('btn:1', 'Netflix', 'Netflix - 1M'), modelItem('btn:2', 'Netflix', 'Netflix - 3M')], 'categories' => [['name' => 'Streaming', 'type' => 'digital']]],
        fn () => throw new RuntimeException('Upstream timed out'),
    ]);

    $this->artisan('suppliers:enrich-batch')->assertFailed();

    $stopped = CatalogEnrichment::query()->sole();
    expect($stopped->status)->toBe(CatalogEnrichmentStatus::Failed)
        ->and(array_keys($stopped->answers['items']))->toBe(['btn:1', 'btn:2'])
        ->and($stopped->answers['categories'])->toBe([['name' => 'Streaming', 'type' => 'digital']]);

    // The supplier renamed one answered item since: only it and the unanswered one are asked again.
    SupplierCatalogExport::query()->where('supplier_id', $supplier->id)->sole()->update(['items' => [exportedItem('btn:1', 'NETFLIX 1M'), exportedItem('btn:2', 'NETFLIX 3 MONTHS'), exportedItem('btn:3', 'NETFLIX 6M')]]);
    CatalogEnrichment::factory()->for($supplier)->create();
    SupplierCatalogEnricher::fake([
        ['items' => [modelItem('btn:2', 'Netflix', 'Netflix - 3M'), modelItem('btn:3', 'Netflix', 'Netflix - 6M')], 'categories' => []],
    ])->preventStrayPrompts();

    $this->artisan('suppliers:enrich-batch')->assertSuccessful();

    $resumed = CatalogEnrichment::query()->latest('id')->first();
    expect($resumed->status)->toBe(CatalogEnrichmentStatus::Ready)
        ->and($resumed->requests_count)->toBe(1)
        ->and(array_column($resumed->result['items'], 'key'))->toBe(['btn:1', 'btn:2', 'btn:3']);
    SupplierCatalogEnricher::assertPrompted(fn (AgentPrompt $prompt): bool => ! $prompt->contains('"key":"btn:1"'));
});

it('pauses automatic runs when a proxy reports the account out of credit, until a manual run gets an answer', function () {
    fakeTelegram();
    $supplier = exportedSupplier([exportedItem('btn:1', 'NETFLIX 1M')]);
    CatalogEnrichment::factory()->for($supplier)->create();
    SupplierCatalogEnricher::fake(fn () => throw new RequestException(new ClientResponse(new Psr7Response(403, [], '{"code":"INSUFFICIENT_BALANCE","message":"Insufficient account balance"}'))));

    $this->artisan('suppliers:enrich-batch')->assertFailed();

    expect(CatalogEnrichment::query()->sole()->error)->toStartWith('The AI provider account has no credit left, so runs no longer start on their own.');

    waitingItem($supplier, 'btn:2', 'NETFLIX 3M');
    $enricher = app(CatalogEnricher::class);
    expect($enricher->requestNewItems($supplier))->toStartWith('AI enrichment is paused')
        ->and($enricher->requestNewItems($supplier, CatalogEnrichmentTrigger::Manual))->toBeNull();

    SupplierCatalogEnricher::fake([['items' => [modelItem('btn:2', 'Netflix', 'Netflix - 3M')], 'categories' => []]]);
    $this->artisan('suppliers:enrich-batch')->assertSuccessful();

    expect($enricher->pausedReason())->toBeNull();
});

it('starts a run on its own only for a small backlog, and leaves a larger one to the admin', function () {
    config(['enrichment.auto_max_items' => 2]);
    $supplier = Supplier::factory()->create();
    foreach (['btn:1', 'btn:2', 'btn:3'] as $key) {
        waitingItem($supplier, $key, "ITEM {$key}");
    }
    $enricher = app(CatalogEnricher::class);

    expect($enricher->requestNewItems($supplier))->toStartWith('3 items wait for an AI proposal, more than a run starts for on its own (2).')
        ->and(CatalogEnrichment::query()->count())->toBe(0)
        ->and($enricher->requestNewItems($supplier, CatalogEnrichmentTrigger::Manual))->toBeNull()
        ->and(CatalogEnrichment::query()->sole()->items_total)->toBe(3);
});
