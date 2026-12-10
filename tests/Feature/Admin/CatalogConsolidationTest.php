<?php

use App\Enums\ImportItemDecision;
use App\Models\ImportBatch;
use App\Models\ImportBatchItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\SupplierOffer;
use App\Models\User;
use App\Models\WalletTopUp;
use Illuminate\Http\UploadedFile;

beforeEach(function () {
    $this->admin = User::factory()->create(['is_admin' => true]);
});

/**
 * One enriched item of an upload.
 *
 * @return array<string, mixed>
 */
function listing(string $key, string $cost, string $title, string $variant): array
{
    return [
        'key' => $key,
        'name' => strtoupper($variant),
        'cost_credits' => $cost,
        'in_stock' => true,
        'product' => ['title' => $title, 'type' => 'digital', 'description' => "{$title} for everyday work."],
        'variant' => ['name' => $variant, 'details' => null, 'hidden_description' => 'Sign in after purchase.'],
    ];
}

function pricedSupplier(): Supplier
{
    $supplier = Supplier::factory()->create();
    WalletTopUp::factory()->for($supplier)->create();

    return $supplier;
}

/**
 * Upload a file for the supplier, as Admin → Imports does, and return its batch.
 *
 * @param  list<array<string, mixed>>  $items
 */
function uploadListings(User $admin, Supplier $supplier, array $items): ImportBatch
{
    $file = UploadedFile::fake()->createWithContent('batch.json', (string) json_encode(['schema_version' => 1, 'full_catalog' => false, 'items' => $items]));

    test()->actingAs($admin)->post(route('admin.imports.store'), ['supplier_id' => $supplier->id, 'file' => $file])->assertSessionHasNoErrors();

    return ImportBatch::query()->where('supplier_id', $supplier->id)->latest('id')->firstOrFail();
}

it('proposes one new product for the tiers of one product and puts them all on it', function () {
    $supplier = pricedSupplier();
    $batch = uploadListings($this->admin, $supplier, [
        listing('btn:1', '3.5', 'Wapio WhatsApp API', 'Wapio WhatsApp API Starter - 1M'),
        listing('btn:2', '7.5', 'Wapio WhatsApp API', 'Wapio WhatsApp API Pro - 1M'),
        listing('btn:3', '16.5', 'Wapio WhatsApp API', 'Wapio WhatsApp API Growth - 1M'),
        listing('btn:4', '31', 'Wapio WhatsApp API', 'Wapio WhatsApp API Agency - 1M'),
    ]);
    $decisions = $batch->items()->orderBy('id')->get()->map(fn (ImportBatchItem $item): array => [$item->decision, $item->target_product_id]);

    expect($decisions->all())->toBe([
        [ImportItemDecision::NewProduct, null],
        [ImportItemDecision::NewVariant, null],
        [ImportItemDecision::NewVariant, null],
        [ImportItemDecision::NewVariant, null],
    ]);

    $this->post(route('admin.imports.apply', $batch))->assertRedirect();

    expect(Product::query()->sole()->variants()->count())->toBe(4);
});

it('keeps the cheaper of one supplier\'s two listings of the same variant', function () {
    $supplier = pricedSupplier();
    $batch = uploadListings($this->admin, $supplier, [
        listing('btn:1', '2.85', 'Udemy', 'Udemy Personal Plan - 1 Month'),
        listing('btn:2', '1.28', 'Udemy', 'Udemy Personal Plan - 1M'),
    ]);
    $items = $batch->items()->get()->keyBy('supplier_item_key');

    expect($items['btn:1']->decision)->toBe(ImportItemDecision::Skip)
        ->and($items['btn:1']->payload['consolidation']['note'])->toContain('already offers for 1.28 credits')
        ->and($items['btn:2']->decision)->toBe(ImportItemDecision::NewProduct);

    $this->post(route('admin.imports.apply', $batch))->assertRedirect();

    expect(ProductVariant::query()->sole()->supplierOffers()->sole()->supplier_item_key)->toBe('btn:2');
});

it('makes two suppliers\' listings of one variant two offers of it and buys from the cheaper', function () {
    $first = pricedSupplier();
    $second = pricedSupplier();
    $firstBatch = uploadListings($this->admin, $first, [listing('btn:1', '1.00', 'iLovePDF', 'iLovePDF Premium - 12M')]);
    $secondBatch = uploadListings($this->admin, $second, [listing('btn:9', '0.48', 'ilovepdf', 'iLovePDF Premium - 1 Year')]);

    $secondItem = $secondBatch->items()->sole();
    expect($firstBatch->items()->sole()->decision)->toBe(ImportItemDecision::NewProduct)
        ->and($secondItem->decision)->toBe(ImportItemDecision::NewVariant)
        ->and($secondItem->payload['product']['title'])->toBe('iLovePDF')
        ->and($secondItem->payload['variant']['name'])->toBe('iLovePDF Premium - 12M');

    $this->post(route('admin.imports.apply', $secondBatch))->assertRedirect();
    $this->post(route('admin.imports.apply', $firstBatch))->assertRedirect();

    $variant = ProductVariant::query()->sole();
    expect(Product::query()->count())->toBe(1)
        ->and(SupplierOffer::query()->where('product_variant_id', $variant->id)->count())->toBe(2)
        ->and($variant->supplier_id)->toBe($second->id);
});

it('files an alias and a differently written duration under the catalog product and variant', function () {
    $product = Product::factory()->create(['title' => 'Google AI', 'is_visible' => true]);
    $variant = ProductVariant::factory()->for($product)->create(['name' => 'Google AI Pro - 3M']);
    $batch = uploadListings($this->admin, pricedSupplier(), [
        listing('btn:1', '2.21', 'Gemini', 'Gemini Pro - 3 Months'),
        listing('btn:2', '9.00', 'Gemini', 'Gemini Ultra - 1 Year'),
    ]);
    $items = $batch->items()->get()->keyBy('supplier_item_key');

    expect($items['btn:1']->decision)->toBe(ImportItemDecision::Link)
        ->and($items['btn:1']->target_variant_id)->toBe($variant->id)
        ->and($items['btn:2']->decision)->toBe(ImportItemDecision::NewVariant)
        ->and($items['btn:2']->target_product_id)->toBe($product->id)
        ->and($items['btn:2']->payload['product']['title'])->toBe('Google AI');
});

it('never changes a decision the admin made, and lets later items group with it', function () {
    $supplier = pricedSupplier();
    $batch = uploadListings($this->admin, $supplier, [listing('btn:1', '1.5', 'CapCut', 'CapCut Pro - 1M')]);
    $item = $batch->items()->sole();
    $this->patch(route('admin.imports.items.update', [$batch, $item]), ['decision' => 'skip'])->assertSessionHasNoErrors();

    $later = uploadListings($this->admin, pricedSupplier(), [listing('btn:7', '1.7', 'CapCut Pro', 'CapCut Pro - 1M')]);

    expect($item->refresh()->decision)->toBe(ImportItemDecision::Skip)
        ->and($later->items()->sole()->decision)->toBe(ImportItemDecision::NewProduct)
        ->and($later->items()->sole()->payload['product']['title'])->toBe('CapCut');
});

it('regroups decisions the AI filled in before they carried a marker', function () {
    $supplier = pricedSupplier();
    $earlier = fn (string $key, string $variant): ImportBatchItem => ImportBatchItem::factory()
        ->for(ImportBatch::factory()->for($supplier), 'batch')
        ->create([
            'supplier_item_key' => $key,
            'decision' => ImportItemDecision::NewProduct,
            'payload' => [...listing($key, '4', 'Spotify', $variant), 'ai' => ['decision' => 'new_product', 'target' => null, 'note' => null]],
        ]);
    $first = $earlier('btn:1', 'Spotify Premium - 1M');
    $second = $earlier('btn:2', 'Spotify Premium - 3M');

    uploadListings($this->admin, pricedSupplier(), [listing('btn:9', '1', 'Netflix', 'Netflix - 1M')]);

    expect($first->refresh()->decision)->toBe(ImportItemDecision::NewProduct)
        ->and($second->refresh()->decision)->toBe(ImportItemDecision::NewVariant);
});

it('previews the review recommendations of a file without saving anything', function () {
    $supplier = pricedSupplier();
    $path = tempnam(sys_get_temp_dir(), 'batch');
    file_put_contents($path, (string) json_encode(['schema_version' => 1, 'full_catalog' => false, 'items' => [
        listing('btn:1', '2.85', 'Udemy', 'Udemy Personal Plan - 1M'),
        listing('btn:2', '1.28', 'Udemy', 'Udemy Personal Plan - 1M'),
    ]]));

    $this->artisan('suppliers:validate-batch', ['file' => $path, '--supplier' => $supplier->id])
        ->expectsOutputToContain('Review preview')
        ->expectsOutputToContain('which this supplier already offers for 1.28 credits')
        ->assertSuccessful();

    expect(ImportBatch::query()->count())->toBe(0);
    unlink($path);
});

it('flags two suppliers\' variants whose names differ only by a label, without merging them', function () {
    $first = uploadListings($this->admin, pricedSupplier(), [listing('btn:1', '0.29', 'Adobe Express', 'Adobe Express - 12M (Link)')]);
    $second = uploadListings($this->admin, pricedSupplier(), [listing('btn:2', '0.20', 'Adobe Express', 'Adobe Express - 12M')]);

    $labelled = $first->items()->sole();
    $bare = $second->items()->sole();
    expect($labelled->decision)->toBe(ImportItemDecision::NewProduct)
        ->and($bare->decision)->toBe(ImportItemDecision::NewVariant)
        ->and($bare->payload['variant']['name'])->toBe('Adobe Express - 12M')
        ->and($bare->payload['consolidation']['note'])->toContain('Possibly the same variant as "Adobe Express - 12M (Link)"')
        ->and($labelled->payload['consolidation']['note'])->toContain('Possibly the same variant as "Adobe Express - 12M"');
});

it('does not flag a supplier\'s own plans that a label tells apart', function () {
    $batch = uploadListings($this->admin, pricedSupplier(), [
        listing('btn:1', '3.00', 'Spotify', 'Spotify Premium - 1M'),
        listing('btn:2', '4.10', 'Spotify', 'Spotify Premium - 1M (Family Key)'),
    ]);

    expect($batch->items()->get()->pluck('payload.consolidation.note')->filter()->all())->toBe([]);
});

it('keeps a service known by its own name apart from the brand it comes from', function () {
    $batch = uploadListings($this->admin, pricedSupplier(), [
        listing('btn:1', '0.98', 'Amazon Prime', 'Amazon Prime - 1M'),
        listing('btn:2', '1.26', 'Prime Video', 'Prime Video - 6M'),
    ]);

    expect($batch->items()->get()->pluck('decision')->all())->toBe([ImportItemDecision::NewProduct, ImportItemDecision::NewProduct]);
});
