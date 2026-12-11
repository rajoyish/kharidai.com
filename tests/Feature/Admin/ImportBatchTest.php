<?php

use App\Enums\ImportBatchSource;
use App\Enums\ImportBatchStatus;
use App\Enums\ImportItemDecision;
use App\Enums\ImportItemKind;
use App\Enums\ImportItemStatus;
use App\Models\CatalogAuditLog;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\ImportBatchItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\SupplierCatalogExport;
use App\Models\SupplierOffer;
use App\Models\User;
use App\Models\WalletTopUp;
use App\Services\CatalogImport\ImportBatchBuilder;
use App\Services\Telegram\Scanner\ApplyScanObservations;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function importItem(array $overrides = []): array
{
    return [
        'key' => 'name:reelbox 1 month',
        'name' => 'ReelBox 1 Month',
        'cost_credits' => '2.04',
        'in_stock' => true,
        'product' => ['title' => 'ReelBox', 'type' => 'digital', 'description' => 'Stream films and series.'],
        'variant' => ['name' => '1 Month', 'details' => null, 'hidden_description' => 'Log in with the sent email.'],
        'guide' => null,
        ...$overrides,
    ];
}

/**
 * @param  list<array<string, mixed>>  $items
 */
function importFile(array $items, bool $fullCatalog = true): UploadedFile
{
    return UploadedFile::fake()->createWithContent('batch.json', (string) json_encode([
        'schema_version' => 1,
        'full_catalog' => $fullCatalog,
        'items' => $items,
    ]));
}

function pendingImportItem(Supplier $supplier, array $attributes = []): ImportBatchItem
{
    return ImportBatchItem::factory()
        ->for(ImportBatch::factory()->for($supplier), 'batch')
        ->create($attributes);
}

it('turns an uploaded catalog file into a batch of new items with coin names removed', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();

    $response = $this->actingAs($admin)->post(route('admin.imports.store'), [
        'supplier_id' => $supplier->id,
        'file' => importFile([importItem(['name' => 'ReelBox 1 Month for USDT'])]),
    ]);

    $batch = ImportBatch::query()->sole();
    $response->assertRedirect(route('admin.imports.show', $batch));
    $item = $batch->items()->sole();
    expect($batch->status)->toBe(ImportBatchStatus::Pending)
        ->and($batch->created_by)->toBe($admin->id)
        ->and($item->kind)->toBe(ImportItemKind::New)
        ->and($item->payload['name'])->toBe('ReelBox 1 Month for credits');
});

it('rejects an upload that breaks the import schema', function (array $item, string $message) {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)
        ->post(route('admin.imports.store'), ['supplier_id' => Supplier::factory()->create()->id, 'file' => importFile([$item])])
        ->assertSessionHasErrors(['file' => $message]);

    expect(ImportBatch::query()->count())->toBe(0);
})->with([
    'description over one paragraph' => [importItem(['product' => ['title' => 'ReelBox', 'description' => "One.\n\nTwo."]]), 'Item 1: keep the description to one paragraph with no line breaks. Put the rest in variant.hidden_description or the guide.'],
    'description that says how the order is fulfilled' => [importItem(['product' => ['title' => 'ReelBox', 'description' => 'ReelBox Premium unlocks every film once you open the invite link.']]), 'Item 1: product.description is public, so it must not reveal how it is delivered or activated ("invite link"). Keep it to what the product is and does; put delivery, activation, warranty and usage notes in the members-only terms.'],
    'description that names a supplier or price mechanics' => [importItem(['product' => ['title' => 'ReelBox', 'description' => 'Cheap ReelBox Premium from a trusted supplier.']]), 'Item 1: product.description is public, so it must not reveal where the store sources it ("supplier"), or discount or promotion mechanics ("cheap"). Keep it to what the product is and does; put delivery, activation, warranty and usage notes in the members-only terms.'],
    'SEO description with warranty terms' => [importItem(['product' => ['title' => 'ReelBox', 'description' => 'ReelBox streams films.', 'seo_description' => 'Get ReelBox in Nepal with a full 1-month warranty.']]), 'Item 1: product.seo_description is public, so it must not reveal warranty terms ("warranty"). Keep it to what the product is and does; put delivery, activation, warranty and usage notes in the members-only terms.'],
    'description with a single line break' => [importItem(['product' => ['title' => 'ReelBox', 'description' => "One.\nTwo."]]), 'Item 1: keep the description to one paragraph with no line breaks. Put the rest in variant.hidden_description or the guide.'],
    'zero price' => [importItem(['cost_credits' => '0']), 'Item 1: cost_credits must be more than 0.'],
    'day-based validity as a fraction of a month' => [importItem(['variant' => ['name' => 'QuillNote - 45D', 'validity_months' => 1.5]]), 'Item 1: validity_months must be a whole number of months. Leave day-based durations null.'],
    'validity on a service' => [importItem(['product' => ['title' => 'OrbitShield Setup', 'type' => 'service', 'description' => 'Router setup.'], 'variant' => ['name' => 'OrbitShield Setup - 3M', 'validity_months' => 3]]), 'Item 1: validity_months only applies to digital products, not service.'],
]);

it('rejects keys that differ only by surrounding whitespace', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)->post(route('admin.imports.store'), [
        'supplier_id' => Supplier::factory()->create()->id,
        'file' => importFile([importItem(['key' => 'lp-1m']), importItem(['key' => ' lp-1m '])]),
    ])->assertSessionHasErrors(['file' => 'Item 2 repeats a key another item uses.']);

    expect(ImportBatch::query()->count())->toBe(0);
});

it('rejects an upload that is not JSON', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)
        ->post(route('admin.imports.store'), [
            'supplier_id' => Supplier::factory()->create()->id,
            'file' => UploadedFile::fake()->createWithContent('batch.json', 'not json'),
        ])
        ->assertSessionHasErrors(['file' => 'The file is not valid JSON.']);
});

it('validates, previews and applies enriched catalog metadata', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    WalletTopUp::factory()->for($supplier)->create();
    $category = Category::factory()->create(['name' => 'Sol Design Tools', 'type' => 'digital']);
    $listing = importItem([
        'product' => [
            'title' => 'Canvas Studio',
            'type' => 'digital',
            'description' => 'Design presentations and illustrations with one editing workspace.',
            'seo_title' => 'Canvas Studio Design Tools in Nepal',
            'seo_description' => 'Create presentations and illustrations with Canvas Studio.',
            'category_slugs' => [$category->slug],
        ],
        'variant' => ['name' => 'Canvas Studio - 3M', 'validity_months' => 3, 'details' => 'Individual access.'],
    ]);

    $file = importFile([$listing], false);
    $this->artisan('suppliers:validate-batch', ['file' => $file->getPathname()])->assertSuccessful();
    expect(ImportBatch::query()->count())->toBe(0);

    $this->actingAs($admin)->post(route('admin.imports.store'), [
        'supplier_id' => $supplier->id,
        'file' => $file,
    ])->assertRedirect();
    $batch = ImportBatch::query()->sole();
    $item = $batch->items()->sole();

    $this->get(route('admin.imports.show', $batch))->assertInertia(fn (Assert $page) => $page
        ->where('items.0.payload.product.seo_title', 'Canvas Studio Design Tools in Nepal')
        ->where('items.0.payload.product.category_slugs.0', $category->slug)
        ->where('items.0.payload.variant.validity_months', 3));
    $this->patch(route('admin.imports.items.update', [$batch, $item]), ['decision' => 'new_product'])->assertSessionHasNoErrors();
    $this->post(route('admin.imports.apply', $batch))->assertRedirect();

    $product = Product::query()->sole();
    $variant = $product->variants()->sole();
    expect($product->is_visible)->toBeFalse()
        ->and($product->seo_title)->toBe('Canvas Studio Design Tools in Nepal')
        ->and($product->seo_description)->toBe('Create presentations and illustrations with Canvas Studio.')
        ->and($product->categories()->sole()->is($category))->toBeTrue()
        ->and($variant->name)->toBe('Canvas Studio - 3M')
        ->and($variant->validity_months)->toBe(3)
        ->and($variant->details)->toBe('Individual access.');
});

it('rejects a category slug that does not exist or has the wrong product type', function (?string $categoryType) {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    $slug = $categoryType === null
        ? 'unlisted-category'
        : Category::factory()->create(['type' => $categoryType])->slug;
    $item = importItem();
    $item['product']['category_slugs'] = [$slug];

    $this->actingAs($admin)->post(route('admin.imports.store'), [
        'supplier_id' => $supplier->id,
        'file' => importFile([$item]),
    ])->assertSessionHasErrors(['file' => $categoryType === null
        ? "Item 1: category {$slug} does not exist. Use a slug from categories.json, or declare it in the file's categories list with a name and type."
        : "Item 1: category {$slug} matches the existing physical category {$slug}, which a digital product cannot use. Use another category, or a name that does not match it."]);

    expect(ImportBatch::query()->count())->toBe(0);
})->with(['unknown' => [null], 'wrong type' => ['physical']]);

it('keeps a new product pending, with nothing written, if its category has changed since review', function (Closure $categorySlug, string $error) {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    WalletTopUp::factory()->for($supplier)->create();
    $slug = $categorySlug();
    $item = pendingImportItem($supplier, ['decision' => ImportItemDecision::NewProduct]);
    $item->update(['payload' => [...$item->payload, 'product' => [...$item->payload['product'], 'category_slugs' => [$slug]]]]);

    $this->actingAs($admin)->post(route('admin.imports.apply', $item->batch))->assertRedirect();

    expect($item->refresh()->status)->toBe(ImportItemStatus::Pending)
        ->and($item->error)->toBe(str_replace(':slug', $slug, $error))
        ->and(Product::query()->count())->toBe(0)
        ->and(ProductVariant::query()->count())->toBe(0)
        ->and(SupplierOffer::query()->count())->toBe(0)
        ->and($item->batch->refresh()->status)->toBe(ImportBatchStatus::Pending);
})->with([
    'removed' => [fn (): string => 'removed-category', 'Category :slug no longer exists.'],
    'retyped to physical' => [fn (): string => Category::factory()->create(['type' => 'physical'])->slug, 'Category :slug is physical, which a digital product cannot use.'],
]);

it('creates one hidden product from several plans, sharing categories, without rounding days into months', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    WalletTopUp::factory()->for($supplier)->create();
    $category = Category::factory()->create(['name' => 'Note Apps', 'type' => 'digital']);
    $lumaPad = [
        'title' => 'LumaPad Pro',
        'type' => 'digital',
        'description' => 'Keep sketches, handwritten notes and typed pages in one workspace.',
        'seo_title' => 'LumaPad Pro in Nepal - Sketch and Take Notes',
        'seo_description' => 'Keep sketches, handwritten notes and typed pages together with LumaPad Pro.',
        'category_slugs' => ['note-apps'],
    ];
    $file = importFile([
        importItem(['key' => 'lp-1m', 'name' => 'LUMAPAD pro 1 mo', 'cost_credits' => '2.40', 'product' => $lumaPad, 'variant' => ['name' => 'LumaPad Pro - 1M', 'validity_months' => 1, 'hidden_description' => 'Warranty covers the access period.']]),
        importItem(['key' => 'lp-12m', 'name' => 'lumapad PRO 12 month', 'cost_credits' => '21.75', 'product' => $lumaPad, 'variant' => ['name' => 'LumaPad Pro - 12M', 'validity_months' => 12]]),
        importItem(['key' => 'qn-30d', 'name' => 'Quillnote TEAM 30 days', 'cost_credits' => '1.10', 'product' => [
            'title' => 'QuillNote Team',
            'type' => 'digital',
            'description' => 'Shared notebooks for a small group.',
            'category_slugs' => ['note-apps'],
        ], 'variant' => ['name' => 'QuillNote Team - 30D', 'validity_months' => null]]),
    ], false);

    $this->artisan('suppliers:validate-batch', ['file' => $file->getPathname()])->assertSuccessful();
    expect(ImportBatch::query()->count())->toBe(0);

    $this->actingAs($admin)->post(route('admin.imports.store'), ['supplier_id' => $supplier->id, 'file' => $file])->assertRedirect();
    $batch = ImportBatch::query()->sole();
    $items = $batch->items()->get()->keyBy('supplier_item_key');
    $this->get(route('admin.imports.show', $batch))->assertInertia(fn (Assert $page) => $page
        ->has('items', 3)
        ->where('items.1.payload.product.category_slugs', ['note-apps'])
        ->where('items.2.payload.variant.validity_months', null));
    // Review proposes each product once; its other plan joins it as a variant.
    expect($items['lp-1m']->decision)->toBe(ImportItemDecision::NewProduct)
        ->and($items['lp-12m']->decision)->toBe(ImportItemDecision::NewVariant)
        ->and($items['lp-12m']->target_product_id)->toBeNull()
        ->and($items['qn-30d']->decision)->toBe(ImportItemDecision::NewProduct);
    $this->post(route('admin.imports.apply', $batch))->assertRedirect();
    $lumaPadProduct = Product::query()->where('title', 'LumaPad Pro')->sole();

    expect($batch->refresh()->status)->toBe(ImportBatchStatus::Applied)
        ->and(Product::query()->count())->toBe(2)
        ->and(Product::query()->where('is_visible', true)->exists())->toBeFalse()
        ->and($lumaPadProduct->refresh()->seo_title)->toBe('LumaPad Pro in Nepal - Sketch and Take Notes')
        ->and($lumaPadProduct->categories()->pluck('categories.id')->all())->toBe([$category->id])
        ->and($lumaPadProduct->variants()->orderBy('validity_months')->get()->map->only(['name', 'validity_months', 'hidden_description'])->all())->toBe([
            ['name' => 'LumaPad Pro - 1M', 'validity_months' => 1, 'hidden_description' => '<p>Warranty covers the access period.</p>'],
            ['name' => 'LumaPad Pro - 12M', 'validity_months' => 12, 'hidden_description' => null],
        ]);
    $quillNote = Product::query()->where('title', 'QuillNote Team')->sole();
    expect($quillNote->categories()->sole()->is($category))->toBeTrue()
        ->and($quillNote->variants()->sole()->only(['name', 'validity_months', 'in_stock']))->toBe(['name' => 'QuillNote Team - 30D', 'validity_months' => null, 'in_stock' => true])
        ->and(SupplierOffer::query()->whereNull('product_variant_id')->count())->toBe(0)
        ->and(SupplierOffer::query()->pluck('cost_credits', 'supplier_item_key')->all())->toEqualCanonicalizing(['lp-1m' => '2.40000000', 'lp-12m' => '21.75000000', 'qn-30d' => '1.10000000']);
});

it('still imports a schema v1 file without enrichment', function (array $product, array $variant) {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    WalletTopUp::factory()->for($supplier)->create();

    $this->actingAs($admin)->post(route('admin.imports.store'), [
        'supplier_id' => $supplier->id,
        'file' => importFile([importItem(['product' => $product, 'variant' => $variant])]),
    ])->assertSessionHasNoErrors();
    $batch = ImportBatch::query()->sole();
    $this->patch(route('admin.imports.items.update', [$batch, $batch->items()->sole()]), ['decision' => 'new_product']);
    $this->post(route('admin.imports.apply', $batch));

    $product = Product::query()->sole();
    expect($product->only(['title', 'is_visible', 'seo_title', 'seo_description']))->toBe(['title' => 'FernByte', 'is_visible' => false, 'seo_title' => null, 'seo_description' => null])
        ->and($product->categories()->count())->toBe(0)
        ->and($product->variants()->sole()->only(['name', 'validity_months']))->toBe(['name' => 'FernByte - 1M', 'validity_months' => null]);
})->with([
    'fields absent' => [
        ['title' => 'FernByte', 'type' => 'digital', 'description' => 'Back up photos.'],
        ['name' => 'FernByte - 1M'],
    ],
    'fields null' => [
        ['title' => 'FernByte', 'type' => 'digital', 'description' => 'Back up photos.', 'seo_title' => null, 'seo_description' => null, 'category_slugs' => null],
        ['name' => 'FernByte - 1M', 'validity_months' => null],
    ],
]);

it('leaves catalog copy alone when an enriched item links to an existing variant', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $category = Category::factory()->create();
    $product = Product::factory()->create(['title' => 'FernByte', 'seo_title' => 'Existing SEO title']);
    $product->categories()->attach($category);
    $variant = ProductVariant::factory()->for($product)->create(['name' => 'FernByte - 6M', 'validity_months' => 6, 'details' => 'Existing details.']);
    $item = pendingImportItem(Supplier::factory()->create());
    $item->update(['payload' => [...$item->payload,
        'product' => ['title' => 'Fernbyte Cloud', 'type' => 'digital', 'description' => 'New copy.', 'seo_title' => 'Proposed SEO title', 'category_slugs' => [Category::factory()->create()->slug]],
        'variant' => ['name' => 'Fernbyte Cloud - 3M', 'validity_months' => 3, 'details' => 'Proposed details.', 'hidden_description' => 'Proposed terms.'],
    ]]);

    $this->actingAs($admin)->patch(route('admin.imports.items.update', [$item->batch, $item]), ['decision' => 'link', 'target_variant_id' => $variant->id]);
    $this->actingAs($admin)->post(route('admin.imports.apply', $item->batch));

    expect($item->refresh()->status)->toBe(ImportItemStatus::Applied)
        ->and($product->refresh()->only(['title', 'seo_title']))->toBe(['title' => 'FernByte', 'seo_title' => 'Existing SEO title'])
        ->and($product->categories()->pluck('categories.id')->all())->toBe([$category->id])
        ->and($variant->refresh()->only(['name', 'validity_months', 'details']))->toBe(['name' => 'FernByte - 6M', 'validity_months' => 6, 'details' => 'Existing details.']);
});

it('drops the proposed copy when an enriched upload changes a linked offer', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $variant = ProductVariant::factory()->create(['name' => 'FernByte - 6M', 'validity_months' => 6]);
    $offer = SupplierOffer::factory()->create(['product_variant_id' => $variant->id, 'supplier_item_key' => 'fb-6m', 'supplier_item_name' => 'fernbyte 6m', 'cost_credits' => '4', 'in_stock' => true]);

    $this->actingAs($admin)->post(route('admin.imports.store'), [
        'supplier_id' => $offer->supplier_id,
        'file' => importFile([importItem(['key' => 'fb-6m', 'name' => 'fernbyte 6m', 'cost_credits' => '4.50', 'variant' => ['name' => 'FernByte - 3M', 'validity_months' => 3]])], false),
    ]);
    $item = ImportBatchItem::query()->sole();
    $this->actingAs($admin)->post(route('admin.imports.apply', $item->batch));

    expect($item->kind)->toBe(ImportItemKind::Changed)
        ->and($item->payload)->not->toHaveKeys(['product', 'variant'])
        ->and($offer->refresh()->cost_credits)->toBe('4.50000000')
        ->and($variant->refresh()->only(['name', 'validity_months']))->toBe(['name' => 'FernByte - 6M', 'validity_months' => 6]);
});

it('adds a variant to a physical product without validity or members-only text', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    WalletTopUp::factory()->for($supplier)->create();
    $product = Product::factory()->physical()->create();
    $item = pendingImportItem($supplier);
    $item->update(['payload' => [...$item->payload, 'variant' => ['name' => 'Desk Lamp - Grey', 'validity_months' => 3, 'details' => 'Grey finish.', 'hidden_description' => 'Members-only terms.']]]);

    $this->actingAs($admin)->patch(route('admin.imports.items.update', [$item->batch, $item]), ['decision' => 'new_variant', 'target_product_id' => $product->id]);
    $this->actingAs($admin)->post(route('admin.imports.apply', $item->batch));

    expect($product->variants()->sole()->only(['name', 'details', 'validity_months', 'hidden_description']))
        ->toBe(['name' => 'Desk Lamp - Grey', 'details' => 'Grey finish.', 'validity_months' => null, 'hidden_description' => null]);
});

it('creates no batch when the catalog already matches', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $variant = ProductVariant::factory()->create();
    $offer = SupplierOffer::factory()->create([
        'product_variant_id' => $variant->id,
        'supplier_item_key' => 'name:reelbox 1 month',
        'supplier_item_name' => 'ReelBox 1 Month',
        'cost_credits' => '2.04',
        'in_stock' => true,
    ]);

    $this->actingAs($admin)
        ->post(route('admin.imports.store'), ['supplier_id' => $offer->supplier_id, 'file' => importFile([importItem()])])
        ->assertRedirect(route('admin.imports.index'));

    expect(ImportBatch::query()->count())->toBe(0);
});

it('raises a linked item missing from a full catalog as disappeared', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $offer = SupplierOffer::factory()->create(['product_variant_id' => ProductVariant::factory(), 'in_stock' => true]);

    $this->actingAs($admin)->post(route('admin.imports.store'), [
        'supplier_id' => $offer->supplier_id,
        'file' => importFile([importItem()]),
    ]);

    $kinds = ImportBatchItem::query()->pluck('kind')->map->value->sort()->values()->all();
    expect($kinds)->toBe(['missing', 'new']);
});

it('links a new item to an existing variant, which then buys from the supplier', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    $variant = ProductVariant::factory()->create(['supplier_id' => null]);
    $item = pendingImportItem($supplier);

    $this->actingAs($admin)
        ->patch(route('admin.imports.items.update', [$item->batch, $item]), ['decision' => 'link', 'target_variant_id' => $variant->id])
        ->assertSessionHasNoErrors();
    $this->actingAs($admin)->post(route('admin.imports.apply', $item->batch))->assertRedirect();

    $offer = SupplierOffer::query()->where('supplier_item_key', $item->supplier_item_key)->sole();
    expect($offer->product_variant_id)->toBe($variant->id)
        ->and($variant->refresh()->supplier_id)->toBe($supplier->id)
        ->and($item->refresh()->status)->toBe(ImportItemStatus::Applied)
        ->and($item->batch->refresh()->status)->toBe(ImportBatchStatus::Applied)
        ->and(CatalogAuditLog::query()->where('action', 'offer_linked')->exists())->toBeTrue();
});

it('requires a target when linking or adding a variant', function (string $decision, string $field, string $message) {
    $admin = User::factory()->create(['is_admin' => true]);
    // A plain scan item proposes no product of its own.
    $item = pendingImportItem(Supplier::factory()->create(), ['payload' => array_diff_key(importItem(['name' => 'NETFLIX 1M']), ['product' => true, 'variant' => true])]);

    $this->actingAs($admin)
        ->patch(route('admin.imports.items.update', [$item->batch, $item]), ['decision' => $decision])
        ->assertSessionHasErrors([$field => $message]);
})->with([
    'link' => ['link', 'target_variant_id', 'Choose the variant to link to.'],
    'new variant' => ['new_variant', 'target_product_id', 'Choose the product to add the variant to.'],
]);

it('only offers apply or skip for a changed item', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $item = pendingImportItem(Supplier::factory()->create(), ['kind' => ImportItemKind::Changed]);

    $this->actingAs($admin)
        ->patch(route('admin.imports.items.update', [$item->batch, $item]), ['decision' => 'new_product'])
        ->assertSessionHasErrors('decision');
});

it('sets one decision for several waiting items at once', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $batch = ImportBatch::factory()->for(Supplier::factory())->create();
    [$first, $second, $untouched] = ImportBatchItem::factory()->for($batch, 'batch')->count(3)->create();

    $this->actingAs($admin)
        ->patch(route('admin.imports.items.bulk-update', $batch), [
            'item_ids' => [$first->id, $second->id],
            'decision' => 'new_product',
            'manual_npr_per_credit' => '250',
        ])
        ->assertSessionHasNoErrors();

    foreach ([$first, $second] as $item) {
        expect($item->refresh()->decision)->toBe(ImportItemDecision::NewProduct)
            ->and($item->pricing_override)->toBe(['cost_basis' => 'manual', 'manual_npr_per_credit' => '250']);
    }
    expect($untouched->refresh()->decision)->toBeNull();
});

it('saves no bulk decision when one selected item does not allow it', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $batch = ImportBatch::factory()->for(Supplier::factory())->create();
    $new = ImportBatchItem::factory()->for($batch, 'batch')->create();
    $changed = ImportBatchItem::factory()->for($batch, 'batch')->create(['kind' => ImportItemKind::Changed]);

    $this->actingAs($admin)
        ->patch(route('admin.imports.items.bulk-update', $batch), ['item_ids' => [$new->id, $changed->id], 'decision' => 'new_product'])
        ->assertSessionHasErrors(['decision' => "\"New product\" does not apply to: {$changed->payload['name']}."]);

    expect($new->refresh()->decision)->toBeNull()
        ->and($changed->refresh()->decision)->toBeNull();
});

it('refuses bulk decisions that need a per-item target or items outside the waiting batch', function (Closure $request, string $field) {
    $admin = User::factory()->create(['is_admin' => true]);
    $batch = ImportBatch::factory()->for(Supplier::factory())->create();
    $item = ImportBatchItem::factory()->for($batch, 'batch')->create();

    $this->actingAs($admin)
        ->patch(route('admin.imports.items.bulk-update', $batch), $request($item))
        ->assertSessionHasErrors($field);

    expect($item->refresh()->decision)->toBeNull();
})->with([
    'link' => [fn (ImportBatchItem $item): array => ['item_ids' => [$item->id], 'decision' => 'link'], 'decision'],
    'new variant without a product' => [fn (ImportBatchItem $item): array => ['item_ids' => [$item->id], 'decision' => 'new_variant'], 'target_product_id'],
    'item of another batch' => [fn (ImportBatchItem $item): array => ['item_ids' => [$item->id, pendingImportItem(Supplier::factory()->create())->id], 'decision' => 'skip'], 'item_ids'],
    'item already applied' => [fn (ImportBatchItem $item): array => ['item_ids' => [$item->id, ImportBatchItem::factory()->for($item->batch, 'batch')->create(['status' => ImportItemStatus::Applied])->id], 'decision' => 'skip'], 'item_ids'],
]);

it('applies only the selected decided items and leaves the rest waiting', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $batch = ImportBatch::factory()->for(Supplier::factory())->create();
    [$selected, $other] = ImportBatchItem::factory()->for($batch, 'batch')->count(2)->create(['decision' => ImportItemDecision::Skip]);

    $this->actingAs($admin)
        ->post(route('admin.imports.apply', $batch), ['item_ids' => [$selected->id]])
        ->assertRedirect();

    expect($selected->refresh()->status)->toBe(ImportItemStatus::Skipped)
        ->and($other->refresh()->status)->toBe(ImportItemStatus::Pending)
        ->and($batch->refresh()->status)->toBe(ImportBatchStatus::Pending);
});

it('creates a hidden product priced by the supplier rule, with members-only text and a draft guide', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    WalletTopUp::factory()->for($supplier)->create();
    $item = pendingImportItem($supplier, ['decision' => ImportItemDecision::NewProduct]);
    $item->update(['payload' => [...$item->payload, 'guide' => ['title' => 'How to activate', 'content' => 'Open the app.']]]);

    $this->actingAs($admin)->post(route('admin.imports.apply', $item->batch))->assertRedirect();

    $product = Product::query()->with(['variants', 'guides'])->sole();
    $variant = $product->variants->sole();
    expect($product->is_visible)->toBeFalse()
        ->and($product->description)->toBe('<p>A short description.</p>')
        ->and($variant->hidden_description)->toBe('<p>Activation steps.</p>')
        ->and((float) $variant->price_npr)->toBeGreaterThan((float) $variant->purchase_price_npr)
        ->and($variant->supplier_id)->toBe($supplier->id)
        ->and($product->guides->sole()->is_published)->toBeFalse()
        ->and($item->refresh()->target_variant_id)->toBe($variant->id);
});

it('keeps an item pending with its reason when the supplier has no credit price yet', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create(['name' => 'Acme']);
    $item = pendingImportItem($supplier, ['decision' => ImportItemDecision::NewProduct]);

    $this->actingAs($admin)->post(route('admin.imports.apply', $item->batch))->assertRedirect();

    $item->refresh();
    expect($item->status)->toBe(ImportItemStatus::Pending)
        ->and($item->error)->toBe('Acme has no credit price yet. Add a top-up, or set a manual credit rate for this item.')
        ->and(Product::query()->count())->toBe(0)
        ->and($item->batch->refresh()->status)->toBe(ImportBatchStatus::Pending);
});

it('prices with a manual credit rate when the item overrides it', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $item = pendingImportItem(Supplier::factory()->create());

    $this->actingAs($admin)->patch(route('admin.imports.items.update', [$item->batch, $item]), [
        'decision' => 'new_product',
        'manual_npr_per_credit' => '150',
    ]);
    $this->actingAs($admin)->post(route('admin.imports.apply', $item->batch));

    expect((float) ProductVariant::query()->sole()->purchase_price_npr)->toBe(375.0);
});

it('applies a changed item to the linked offer', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $variant = ProductVariant::factory()->create();
    $offer = SupplierOffer::factory()->create(['product_variant_id' => $variant->id, 'supplier_item_name' => 'Old name', 'cost_credits' => '1']);
    $item = pendingImportItem($offer->supplier, [
        'kind' => ImportItemKind::Changed,
        'supplier_item_key' => $offer->supplier_item_key,
        'decision' => ImportItemDecision::Apply,
        'payload' => ['name' => 'New name', 'cost_credits' => '3.00000000', 'in_stock' => true],
    ]);

    $this->actingAs($admin)->post(route('admin.imports.apply', $item->batch));

    $offer->refresh();
    expect($offer->supplier_item_name)->toBe('New name')
        ->and($offer->cost_credits)->toBe('3.00000000')
        ->and($variant->refresh()->supplier_cost_credits)->toBe('3.00000000');
});

it('remembers a skipped new item so the next import does not raise it again', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    $item = pendingImportItem($supplier, ['supplier_item_key' => 'name:reelbox 1 month', 'decision' => ImportItemDecision::Skip]);

    $this->actingAs($admin)->post(route('admin.imports.apply', $item->batch));
    $this->actingAs($admin)->post(route('admin.imports.store'), ['supplier_id' => $supplier->id, 'file' => importFile([importItem()], fullCatalog: false)]);

    expect($item->refresh()->status)->toBe(ImportItemStatus::Skipped)
        ->and(SupplierOffer::query()->sole()->ignored_at)->not->toBeNull()
        ->and(ImportBatch::query()->count())->toBe(1);
});

it('rejects a batch without touching the catalog', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $item = pendingImportItem(Supplier::factory()->create(), ['decision' => ImportItemDecision::NewProduct]);

    $this->actingAs($admin)->post(route('admin.imports.reject', $item->batch))->assertRedirect(route('admin.imports.index'));

    expect($item->batch->refresh()->status)->toBe(ImportBatchStatus::Rejected)
        ->and($item->refresh()->status)->toBe(ImportItemStatus::Skipped)
        ->and(Product::query()->count())->toBe(0);
});

it('deletes a finished batch with its items, keeping what approval did and what it skipped', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    $item = pendingImportItem($supplier, ['supplier_item_key' => 'name:reelbox 1 month', 'decision' => ImportItemDecision::Skip]);
    $this->actingAs($admin)->post(route('admin.imports.apply', $item->batch));

    $this->actingAs($admin)->delete(route('admin.imports.destroy', $item->batch))->assertRedirect(route('admin.imports.index'));
    $this->actingAs($admin)->post(route('admin.imports.store'), ['supplier_id' => $supplier->id, 'file' => importFile([importItem()], fullCatalog: false)]);

    expect(ImportBatch::query()->count())->toBe(0)
        ->and(ImportBatchItem::query()->count())->toBe(0)
        ->and(SupplierOffer::query()->sole()->ignored_at)->not->toBeNull();
});

it('refuses to delete a batch that is waiting for review', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $item = pendingImportItem(Supplier::factory()->create());

    $this->actingAs($admin)->delete(route('admin.imports.destroy', $item->batch))->assertConflict();

    expect($item->batch->fresh())->not->toBeNull();
});

it('deletes finished batches once they are past their keeping time, never a waiting one', function () {
    $batch = fn (ImportBatchStatus $status, int $daysAgo): ImportBatch => ImportBatch::factory()->for(Supplier::factory())->create(['status' => $status, 'updated_at' => now()->subDays($daysAgo)]);
    $kept = [
        $batch(ImportBatchStatus::Rejected, ImportBatch::KEEP_REJECTED_DAYS - 1),
        $batch(ImportBatchStatus::Applied, ImportBatch::KEEP_APPLIED_DAYS - 1),
        $batch(ImportBatchStatus::Pending, 365),
    ];
    $batch(ImportBatchStatus::Rejected, ImportBatch::KEEP_REJECTED_DAYS + 1);
    $batch(ImportBatchStatus::Applied, ImportBatch::KEEP_APPLIED_DAYS + 1);

    $this->artisan('model:prune', ['--model' => [ImportBatch::class]])->assertSuccessful();

    expect(ImportBatch::query()->orderBy('id')->pluck('id')->all())->toBe(array_map(fn (ImportBatch $kept): int => $kept->id, $kept));
});
it('shows a batch with each new item\'s quote and suggestions', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    WalletTopUp::factory()->for($supplier)->create();
    $item = pendingImportItem($supplier);

    $this->actingAs($admin)->get(route('admin.imports.show', $item->batch))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Imports/Show')
            ->has('items', 1)
            ->where('items.0.kind', 'new')
            ->whereType('items.0.quote.selling_price_npr', 'double|integer')
        );
});

it('gives each product option its type, so the picker can offer only matching products', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $item = pendingImportItem(Supplier::factory()->create());
    Product::factory()->create(['title' => 'Alpha Pass']);
    Product::factory()->physical()->create(['title' => 'Beta Lamp']);

    $this->actingAs($admin)->get(route('admin.imports.show', $item->batch))
        ->assertInertia(fn (Assert $page) => $page
            ->where('productOptions', fn ($options): bool => collect($options)->contains(fn (array $option): bool => $option['label'] === 'Alpha Pass' && $option['type'] === 'digital')
                && collect($options)->contains(fn (array $option): bool => $option['label'] === 'Beta Lamp' && $option['type'] === 'physical'))
        );
});

it('forbids non-admins from imports', function () {
    $user = User::factory()->create();
    $item = pendingImportItem(Supplier::factory()->create());

    $this->actingAs($user)->get(route('admin.imports.index'))->assertForbidden();
    $this->actingAs($user)->post(route('admin.imports.apply', $item->batch))->assertForbidden();
    $this->actingAs($user)->delete(route('admin.imports.destroy', $item->batch))->assertForbidden();
});

it('updates a new item already waiting for review with a later enriched upload', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    $waiting = pendingImportItem($supplier, [
        'supplier_item_key' => 'lp-1m',
        'decision' => ImportItemDecision::NewProduct,
        'payload' => ['name' => 'LUMAPAD pro 1 mo', 'cost_credits' => '2.00000000', 'in_stock' => true],
    ]);

    $this->actingAs($admin)->post(route('admin.imports.store'), [
        'supplier_id' => $supplier->id,
        'file' => importFile([importItem([
            'key' => 'lp-1m',
            'name' => 'LUMAPAD pro 1 mo',
            'cost_credits' => '2.40',
            'product' => ['title' => 'LumaPad Pro', 'type' => 'digital', 'description' => 'Sketch and take notes.', 'seo_title' => 'LumaPad Pro in Nepal'],
            'variant' => ['name' => 'LumaPad Pro - 1M', 'validity_months' => 1],
        ])], false),
    ])
        ->assertRedirect(route('admin.imports.index'))
        ->assertSessionHas('inertia.flash_data.toast.message', 'No new batch. Updated 1 item already waiting in an earlier batch.');

    $waiting->refresh();
    expect(ImportBatch::query()->count())->toBe(1)
        ->and($waiting->decision)->toBe(ImportItemDecision::NewProduct)
        ->and($waiting->payload['cost_credits'])->toBe('2.40000000')
        ->and($waiting->payload['product']['seo_title'])->toBe('LumaPad Pro in Nepal')
        ->and($waiting->payload['variant'])->toMatchArray(['name' => 'LumaPad Pro - 1M', 'validity_months' => 1]);
});

it('keeps an enriched proposal when a later raw scan sees the same item', function () {
    $supplier = Supplier::factory()->create();
    $waiting = pendingImportItem($supplier, ['supplier_item_key' => 'lp-1m']);
    $proposal = $waiting->payload['product'];

    $result = app(ImportBatchBuilder::class)->build($supplier, ImportBatchSource::Scan, [
        ['key' => 'lp-1m', 'name' => 'LUMAPAD pro 1 mo', 'cost_credits' => '2.75', 'in_stock' => false],
    ], null, false);

    $waiting->refresh();
    expect($result->batch)->toBeNull()
        ->and($result->refreshedCount)->toBe(1)
        ->and($waiting->payload['product'])->toBe($proposal)
        ->and($waiting->payload)->toMatchArray(['name' => 'LUMAPAD pro 1 mo', 'cost_credits' => '2.75000000', 'in_stock' => false]);
});

it('renames an unlinked offer and its raw waiting listing when a later scan reads a fuller name', function () {
    $supplier = Supplier::factory()->create();
    $offer = SupplierOffer::factory()->for($supplier)->unlinked()->create(['supplier_item_key' => 'btn:a1', 'supplier_item_name' => 'USA 50 Usd']);
    $raw = ['name' => 'USA 50 Usd', 'cost_credits' => '47.94000000', 'in_stock' => true, 'product' => ['title' => 'USA 50 Usd', 'type' => 'digital'], 'variant' => ['name' => 'USA 50 Usd']];
    $waiting = pendingImportItem($supplier, ['supplier_item_key' => 'btn:a1', 'payload' => $raw]);

    app(ApplyScanObservations::class)->apply($supplier, [
        ['key' => 'btn:a1', 'name' => 'Example Cards · USA 50 Usd', 'cost_credits' => '47.94', 'in_stock' => true],
    ], false, ImportBatchSource::Scan);

    $waiting->refresh();
    expect($offer->refresh()->supplier_item_name)->toBe('Example Cards · USA 50 Usd')
        ->and($waiting->payload['name'])->toBe('Example Cards · USA 50 Usd')
        ->and($waiting->payload['product']['title'])->toBe('Example Cards · USA 50 Usd')
        ->and($waiting->payload['variant']['name'])->toBe('Example Cards · USA 50 Usd');
});

it('downloads a waiting batch\'s new items as an import file for a local agent', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create(['name' => 'Example Shop']);
    SupplierCatalogExport::factory()->for($supplier)->ready([['key' => 'btn:a1', 'name' => 'NETFLIX 1M', 'cost_credits' => '2.5', 'in_stock' => true, 'supplier_description' => 'Format: Mail | Pass']])->create();
    $batch = ImportBatch::factory()->for($supplier)->create(['created_at' => '2026-12-11 06:13:00']);
    $waiting = fn (string $key, string $name, array $attributes = []): ImportBatchItem => ImportBatchItem::factory()->for($batch, 'batch')->create([
        'supplier_item_key' => $key,
        'payload' => ['name' => $name, 'cost_credits' => '2.50000000', 'in_stock' => true],
        ...$attributes,
    ]);
    $waiting('btn:a1', 'NETFLIX 1M');
    $waiting('btn:a2', 'NETFLIX 3M', ['status' => ImportItemStatus::Applied]);
    $waiting('btn:a3', 'NETFLIX 6M', ['kind' => ImportItemKind::Changed]);

    $response = $this->actingAs($admin)->get(route('admin.imports.download', $batch));

    $response->assertOk()->assertDownload('example-shop-batch-20261211-061300.json');
    $file = json_decode($response->streamedContent(), true);
    expect($file['full_catalog'])->toBeFalse()
        ->and(array_column($file['items'], 'key'))->toBe(['btn:a1'])
        ->and($file['items'][0]['supplier_description'])->toBe('Format: Mail | Pass');
});

it('refuses to download a batch that is no longer waiting for review', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $item = pendingImportItem(Supplier::factory()->create());
    $item->batch->update(['status' => ImportBatchStatus::Applied]);

    $this->actingAs($admin)->get(route('admin.imports.download', $item->batch))->assertConflict();
    $this->actingAs(User::factory()->create())->get(route('admin.imports.download', $item->batch))->assertForbidden();
});

it('tells the admin about a change already waiting in an earlier batch', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $offer = SupplierOffer::factory()->create(['product_variant_id' => ProductVariant::factory(), 'supplier_item_key' => 'fb-6m', 'cost_credits' => '4']);
    $waiting = pendingImportItem($offer->supplier, ['kind' => ImportItemKind::Changed, 'supplier_item_key' => 'fb-6m', 'payload' => ['name' => 'fernbyte 6m', 'cost_credits' => '4.50000000', 'in_stock' => true]]);

    $this->actingAs($admin)->post(route('admin.imports.store'), [
        'supplier_id' => $offer->supplier_id,
        'file' => importFile([importItem(['key' => 'fb-6m', 'name' => 'fernbyte 6m', 'cost_credits' => '5'])], false),
    ])->assertSessionHas('inertia.flash_data.toast.message', 'No new batch. Left out 1 item already waiting in an earlier batch as a change: review that batch first.');

    expect(ImportBatch::query()->count())->toBe(1)
        ->and($waiting->refresh()->payload['cost_credits'])->toBe('4.50000000');
});

it('leaves out an item skipped before unless the upload includes skipped items', function (bool $includeIgnored, string $message, int $batches) {
    $admin = User::factory()->create(['is_admin' => true]);
    $offer = SupplierOffer::factory()->create(['supplier_item_key' => 'qn-30d', 'product_variant_id' => null, 'ignored_at' => now()]);

    $this->actingAs($admin)->post(route('admin.imports.store'), [
        'supplier_id' => $offer->supplier_id,
        'file' => importFile([importItem(['key' => 'qn-30d'])], false),
        'include_ignored' => $includeIgnored,
    ])->assertSessionHas('inertia.flash_data.toast.message', $message);

    expect(ImportBatch::query()->count())->toBe($batches);
})->with([
    'left out' => [false, 'No new batch. Left out 1 item skipped before (qn-30d). Upload again with “Include items skipped before” to review it.', 0],
    'included' => [true, 'Batch created. Review it below.', 1],
]);

it('names a skipped item without the coin its supplier key carries', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $offer = SupplierOffer::factory()->create(['supplier_item_key' => 'qn-usdt-30d', 'product_variant_id' => null, 'ignored_at' => now()]);

    $this->actingAs($admin)->post(route('admin.imports.store'), [
        'supplier_id' => $offer->supplier_id,
        'file' => importFile([importItem(['key' => 'qn-usdt-30d'])], false),
    ])->assertSessionHas('inertia.flash_data.toast.message', 'No new batch. Left out 1 item skipped before (qn-credits-30d). Upload again with “Include items skipped before” to review it.');
});

it('puts plans with the same proposed product under one new product', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    WalletTopUp::factory()->for($supplier)->create();
    $batch = ImportBatch::factory()->for($supplier)->create();
    $product = ['title' => 'OrbitShield VPN', 'type' => 'digital', 'description' => 'Encrypt your connection.', 'category_slugs' => []];
    foreach (['OrbitShield VPN - 12M' => 12, 'OrbitShield VPN - 24M' => 24] as $name => $months) {
        ImportBatchItem::factory()->for($batch, 'batch')->create([
            'decision' => ImportItemDecision::NewProduct,
            'payload' => ['name' => $name, 'cost_credits' => '9.00000000', 'in_stock' => true, 'product' => $product, 'variant' => ['name' => $name, 'validity_months' => $months]],
        ]);
    }
    ImportBatchItem::factory()->for($batch, 'batch')->create([
        'decision' => ImportItemDecision::NewProduct,
        'payload' => ['name' => 'OrbitShield Setup', 'cost_credits' => '3.00000000', 'in_stock' => true, 'product' => [...$product, 'type' => 'service'], 'variant' => ['name' => 'OrbitShield Setup']],
    ]);

    $this->actingAs($admin)->post(route('admin.imports.apply', $batch))->assertRedirect();

    $vpn = Product::query()->where('type', 'digital')->sole();
    expect($batch->refresh()->status)->toBe(ImportBatchStatus::Applied)
        ->and(Product::query()->count())->toBe(2)
        ->and($vpn->variants()->orderBy('validity_months')->pluck('validity_months')->all())->toBe([12, 24])
        ->and(CatalogAuditLog::query()->where('action', 'product_created')->count())->toBe(2);
});

it('measures text limits after coin names become credits', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)->post(route('admin.imports.store'), [
        'supplier_id' => Supplier::factory()->create()->id,
        'file' => importFile([importItem(['product' => ['title' => 'ReelBox', 'description' => 'Films.', 'seo_title' => str_repeat('a', 250).' USDT']])]),
    ])->assertSessionHasErrors(['file' => 'The items.0.product.seo_title field must not be greater than 255 characters.']);

    expect(ImportBatch::query()->count())->toBe(0);
});

it('cuts scanned text to the catalog columns after coin names become credits', function () {
    $supplier = Supplier::factory()->create();
    $name = str_repeat('a', 250).' USDT';

    $result = app(ImportBatchBuilder::class)->build($supplier, ImportBatchSource::Scan, [
        ['key' => 'long', 'name' => $name, 'cost_credits' => '1', 'in_stock' => true],
    ], null, false);

    $payload = $result->batch->items()->sole()->payload;
    expect($payload['name'])->toBe(str_repeat('a', 250).' cred')
        ->and($payload['product']['title'])->toBe(str_repeat('a', 250).' cred')
        ->and($payload['variant']['name'])->toBe(str_repeat('a', 250).' cred');
});

it('leaves out sold-out items not yet in the catalog, but still records a linked offer selling out', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $offer = SupplierOffer::factory()->create(['product_variant_id' => ProductVariant::factory(), 'supplier_item_key' => 'fb-6m', 'supplier_item_name' => 'fernbyte 6m', 'cost_credits' => '4', 'in_stock' => true]);
    $file = importFile([
        importItem(['key' => 'fb-6m', 'name' => 'fernbyte 6m', 'cost_credits' => '4', 'in_stock' => false]),
        importItem(['key' => 'qn-30d', 'name' => 'Quillnote TEAM 30 days', 'in_stock' => false]),
    ], false);

    $this->artisan('suppliers:validate-batch', ['file' => $file->getPathname()])
        ->expectsOutputToContain('2 items are sold out')
        ->assertSuccessful();
    $this->actingAs($admin)->post(route('admin.imports.store'), ['supplier_id' => $offer->supplier_id, 'file' => $file])
        ->assertSessionHas('inertia.flash_data.toast.message', 'Batch created. Review it below. Left out 1 sold-out item that is not in the catalog yet.');
    $item = ImportBatchItem::query()->sole();
    $this->actingAs($admin)->post(route('admin.imports.apply', $item->batch));

    expect($item->kind)->toBe(ImportItemKind::Changed)
        ->and($item->supplier_item_key)->toBe('fb-6m')
        ->and($offer->refresh()->in_stock)->toBeFalse()
        ->and(SupplierOffer::query()->where('supplier_item_key', 'qn-30d')->exists())->toBeFalse();
});

it('only lets a sold-out new item be linked or skipped', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $item = pendingImportItem(Supplier::factory()->create());
    $item->update(['payload' => [...$item->payload, 'in_stock' => false]]);

    $this->actingAs($admin)
        ->patch(route('admin.imports.items.update', [$item->batch, $item]), ['decision' => 'new_product'])
        ->assertSessionHasErrors(['decision' => 'This item is sold out at the supplier, so it cannot be added to the catalog yet. Link it to an existing variant or skip it.']);
    $this->actingAs($admin)
        ->patch(route('admin.imports.items.update', [$item->batch, $item]), ['decision' => 'link', 'target_variant_id' => ProductVariant::factory()->create()->id])
        ->assertSessionHasNoErrors();
    $this->actingAs($admin)->get(route('admin.imports.show', $item->batch))
        ->assertInertia(fn (Assert $page) => $page->where('items.0.is_sold_out', true));
});

it('keeps a new product pending, with nothing created, when the item has sold out since it was decided', function (string $decision) {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    WalletTopUp::factory()->for($supplier)->create();
    $product = Product::factory()->create();
    $item = pendingImportItem($supplier, ['decision' => $decision, 'target_product_id' => $decision === 'new_variant' ? $product->id : null]);
    $item->update(['payload' => [...$item->payload, 'in_stock' => false]]);

    $this->actingAs($admin)->post(route('admin.imports.apply', $item->batch))->assertRedirect();

    expect($item->refresh()->status)->toBe(ImportItemStatus::Pending)
        ->and($item->error)->toBe('Sold out at the supplier. It can be added once a scan or upload shows it back in stock.')
        ->and(Product::query()->count())->toBe(1)
        ->and(ProductVariant::query()->count())->toBe(0)
        ->and(SupplierOffer::query()->count())->toBe(0);
})->with(['new product' => ['new_product'], 'new variant' => ['new_variant']]);

/**
 * @param  list<array<string, mixed>>  $categories
 * @param  list<array<string, mixed>>  $items
 */
function importFileWithCategories(array $categories, array $items): UploadedFile
{
    return UploadedFile::fake()->createWithContent('batch.json', (string) json_encode([
        'schema_version' => 1,
        'full_catalog' => false,
        'categories' => $categories,
        'items' => $items,
    ]));
}

/**
 * @param  list<string>  $slugs
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function importItemInCategories(string $key, array $slugs, array $overrides = []): array
{
    $item = importItem(['key' => $key, 'name' => $key, ...$overrides]);
    $item['product']['category_slugs'] = $slugs;

    return $item;
}

it('creates a declared category once, on approval, for every new product that uses it', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    WalletTopUp::factory()->for($supplier)->create();
    $file = importFileWithCategories([['name' => 'CAD & 3D Design', 'type' => 'digital']], [
        importItemInCategories('autodesk-12m', ['cad-3d-design'], ['product' => ['title' => 'Autodesk', 'type' => 'digital', 'description' => 'Design software.']]),
        importItemInCategories('blender-pro', ['cad-3d-designs'], ['product' => ['title' => 'Blender Studio', 'type' => 'digital', 'description' => '3D software.']]),
    ]);

    $this->actingAs($admin)->post(route('admin.imports.store'), ['supplier_id' => $supplier->id, 'file' => $file])->assertRedirect();
    expect(Category::query()->count())->toBe(0);

    $batch = ImportBatch::query()->sole();
    $this->patch(route('admin.imports.items.bulk-update', $batch), ['item_ids' => $batch->items()->pluck('id')->all(), 'decision' => 'new_product'])->assertSessionHasNoErrors();
    $this->post(route('admin.imports.apply', $batch))->assertRedirect();

    $category = Category::query()->sole();
    expect($category->name)->toBe('CAD & 3D Design')
        ->and($category->slug)->toBe('cad-3d-design')
        ->and($category->type?->value)->toBe('digital')
        ->and($category->products()->pluck('title')->sort()->values()->all())->toBe(['Autodesk', 'Blender Studio']);
});

it('matches a differently spelled or declared category to the existing one instead of duplicating it', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    WalletTopUp::factory()->for($supplier)->create();
    $existing = Category::factory()->create(['name' => 'AI Subscriptions', 'slug' => 'ai-subscriptions', 'type' => 'digital']);
    $file = importFileWithCategories([['name' => 'AI subscription', 'type' => 'digital']], [
        importItemInCategories('grok', ['ai-subscription']),
    ]);

    $this->actingAs($admin)
        ->post(route('admin.imports.check'), ['supplier_id' => $supplier->id, 'file' => $file])
        ->assertJsonPath('passed', true)
        ->assertJsonPath('warnings', ['Matched to existing categories instead of creating duplicates: ai-subscription → ai-subscriptions.']);
    $this->post(route('admin.imports.store'), ['supplier_id' => $supplier->id, 'file' => $file])->assertRedirect();
    $item = ImportBatchItem::query()->sole();
    $item->update(['decision' => ImportItemDecision::NewProduct]);
    $this->post(route('admin.imports.apply', $item->batch))->assertRedirect();

    expect($item->payload['product']['category_slugs'])->toBe(['ai-subscriptions'])
        ->and($item->payload['product']['new_categories'])->toBe([])
        ->and(Category::query()->sole()->is($existing))->toBeTrue()
        ->and($existing->products()->count())->toBe(1);
});

it('uses a category an admin made after the upload rather than creating a second one', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    WalletTopUp::factory()->for($supplier)->create();
    $this->actingAs($admin)->post(route('admin.imports.store'), [
        'supplier_id' => $supplier->id,
        'file' => importFileWithCategories([['name' => 'Online Learning', 'type' => 'digital']], [importItemInCategories('udemy', ['online-learning'])]),
    ]);
    $made = Category::factory()->create(['name' => 'Online learning', 'type' => null]);
    $item = ImportBatchItem::query()->sole();
    $item->update(['decision' => ImportItemDecision::NewProduct]);

    $this->post(route('admin.imports.apply', $item->batch))->assertRedirect();

    expect(Category::query()->sole()->is($made))->toBeTrue()
        ->and($made->products()->count())->toBe(1);
});

it('creates no category for an item that is skipped', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    $this->actingAs($admin)->post(route('admin.imports.store'), [
        'supplier_id' => $supplier->id,
        'file' => importFileWithCategories([['name' => 'Business Messaging', 'type' => 'digital']], [importItemInCategories('wapio', ['business-messaging'])]),
    ]);
    $item = ImportBatchItem::query()->sole();
    $item->update(['decision' => ImportItemDecision::Skip]);

    $this->post(route('admin.imports.apply', $item->batch))->assertRedirect();

    expect(Category::query()->count())->toBe(0);
});

it('reports the categories a file would create', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)
        ->post(route('admin.imports.check'), ['file' => importFileWithCategories([['name' => 'Business Messaging', 'type' => 'digital']], [importItemInCategories('wapio', ['business-messaging'])])])
        ->assertJsonPath('warnings', ['1 new category, created when a new product using it is approved: Business Messaging (digital).']);
});

it('rejects a declared category whose type does not fit the product', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)
        ->post(route('admin.imports.check'), ['file' => importFileWithCategories([['name' => 'Web Development', 'type' => 'service']], [importItemInCategories('site', ['web-development'])])])
        ->assertJsonPath('passed', false)
        ->assertJsonPath('errors.0.messages', ['Item 1: the declared category Web Development is service, which a digital product cannot use.']);
});

it('rejects a category declared twice under two spellings', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)
        ->post(route('admin.imports.check'), ['file' => importFileWithCategories([['name' => 'Streaming', 'type' => 'digital'], ['name' => 'streamings', 'type' => 'digital']], [importItemInCategories('tv', ['streaming'])])])
        ->assertJsonPath('passed', false)
        ->assertJsonPath('errors.0.messages', ['The categories list declares the same category twice: streamings.']);
});

it('adds a proposed new product to the catalog product of the same title instead of a second one', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    WalletTopUp::factory()->for($supplier)->create();
    $product = Product::factory()->create(['title' => 'ChatGPT']);
    $item = pendingImportItem($supplier, [
        'decision' => ImportItemDecision::NewProduct,
        'payload' => [...importItem(['name' => 'GPT PRO 1M']), 'product' => ['title' => ' chatgpt ', 'type' => 'digital', 'description' => 'Chat assistant.'], 'variant' => ['name' => 'ChatGPT Pro - 1M', 'details' => null, 'hidden_description' => null]],
    ]);

    $this->actingAs($admin)->post(route('admin.imports.apply', $item->batch))->assertRedirect();

    expect(Product::query()->count())->toBe(1)
        ->and($product->variants()->sole()->name)->toBe('ChatGPT Pro - 1M')
        ->and($item->refresh()->status)->toBe(ImportItemStatus::Applied);
});

it('links a proposed variant the product already has instead of adding a duplicate', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    WalletTopUp::factory()->for($supplier)->create();
    $variant = ProductVariant::factory()->for(Product::factory()->create(['title' => 'ChatGPT']))->create(['name' => 'ChatGPT Plus - 1M']);
    $item = pendingImportItem($supplier, [
        'decision' => ImportItemDecision::NewVariant,
        'target_product_id' => $variant->product_id,
        'payload' => [...importItem(['name' => 'GPT PLUS 1M']), 'variant' => ['name' => 'chatgpt plus - 1m', 'details' => null, 'hidden_description' => null]],
    ]);

    $this->actingAs($admin)->post(route('admin.imports.apply', $item->batch))->assertRedirect();

    expect(ProductVariant::query()->count())->toBe(1)
        ->and(SupplierOffer::query()->sole()->product_variant_id)->toBe($variant->id);
});

it('never adds new plans to a product the catalog reset retired', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();
    WalletTopUp::factory()->for($supplier)->create();
    $retired = Product::factory()->hidden()->create(['title' => 'ChatGPT']);
    $item = pendingImportItem($supplier, [
        'decision' => ImportItemDecision::NewProduct,
        'payload' => [...importItem(['name' => 'GPT PLUS 1M']), 'product' => ['title' => 'ChatGPT', 'type' => 'digital', 'description' => 'Chat assistant.']],
    ]);

    $this->actingAs($admin)->post(route('admin.imports.apply', $item->batch))->assertRedirect();

    expect(Product::query()->count())->toBe(2)
        ->and($retired->variants()->count())->toBe(0);
});

it('accepts official product copy whose brand names only resemble the restricted wording', function (string $title, string $description) {
    $admin = User::factory()->create(['is_admin' => true]);
    $item = importItem(['product' => ['title' => $title, 'description' => $description, 'seo_title' => "{$title} in Nepal - Official Premium Features"]]);

    $this->actingAs($admin)
        ->post(route('admin.imports.store'), ['supplier_id' => Supplier::factory()->create()->id, 'file' => importFile([$item])])
        ->assertSessionHasNoErrors();

    expect(ImportBatch::query()->count())->toBe(1);
})->with([
    'messaging premium' => ['Telegram Premium', 'Telegram Premium doubles upload limits, adds faster downloads, voice-to-text and exclusive stickers, and removes ads from public channels.'],
    'VPN brand' => ['NordVPN', 'NordVPN encrypts your connection on up to ten devices, with threat protection that blocks malware, trackers and intrusive ads.'],
    'education edition' => ['Canva', 'Canva for Education gives classrooms premium templates, brand kits and AI design tools for presentations, posters and video.'],
    'family plan' => ['Microsoft 365', 'Microsoft 365 Family brings Word, Excel, PowerPoint and Outlook to up to six people, each with 1 TB of OneDrive cloud storage.'],
]);
