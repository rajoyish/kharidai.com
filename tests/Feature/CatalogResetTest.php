<?php

use App\Enums\ImportBatchStatus;
use App\Enums\SupplierCatalogExportStatus;
use App\Models\CatalogEnrichment;
use App\Models\Category;
use App\Models\ImportBatchItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductGuide;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\SupplierCatalogExport;
use App\Models\SupplierOffer;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config(['telegram.scanner.api_id' => 12345, 'telegram.scanner.api_hash' => 'secret-api-hash']);
    $this->admin = User::factory()->create(['is_admin' => true]);
});

function resettableSupplier(): Supplier
{
    return Supplier::factory()->create([
        'name' => 'Example Shop',
        'scan_enabled' => true,
        'telegram_bot_username' => '@example_shop_bot',
        'scan_recipe' => ['extract' => ['pattern' => '^(?<name>.+) - (?<price>[0-9.]+)$']],
    ]);
}

it('empties the catalog, keeps ordered products hidden, and queues an export of every supplier', function () {
    Storage::fake('public');
    Storage::disk('public')->put('products/old.webp', 'image');
    $supplier = resettableSupplier();
    $category = Category::factory()->create();

    $sold = ProductVariant::factory()->for(Product::factory())->create();
    OrderItem::create(['order_id' => Order::factory()->create()->id, 'product_variant_id' => $sold->id, 'price' => 1000, 'purchase_price' => 400, 'quantity' => 1]);
    $unsold = ProductVariant::factory()->for(Product::factory()->create(['image' => 'products/old.webp']))->create();
    $unsold->product->categories()->attach($category);
    ProductGuide::factory()->for($unsold->product)->create();
    $soldOffer = SupplierOffer::factory()->for($supplier)->create(['product_variant_id' => $sold->id]);
    $unsoldOffer = SupplierOffer::factory()->for($supplier)->create(['product_variant_id' => $unsold->id]);
    $waiting = ImportBatchItem::factory()->create();
    CatalogEnrichment::factory()->for($supplier)->create();

    $this->artisan('catalog:reset', ['--force' => true, '--without-backup' => true, '--admin' => $this->admin->id])->assertSuccessful();

    $kept = Product::query()->sole();
    expect($kept->is($sold->product))->toBeTrue()
        ->and($kept->is_visible)->toBeFalse()
        ->and($sold->refresh()->in_stock)->toBeFalse()
        ->and(ProductVariant::query()->count())->toBe(1)
        ->and(Category::query()->count())->toBe(0)
        ->and(ProductGuide::query()->count())->toBe(0)
        ->and($soldOffer->refresh()->product_variant_id)->toBeNull()
        ->and($unsoldOffer->refresh()->product_variant_id)->toBeNull()
        ->and($waiting->batch->refresh()->status)->toBe(ImportBatchStatus::Rejected)
        ->and(CatalogEnrichment::query()->count())->toBe(0)
        ->and(SupplierCatalogExport::query()->sole()->status)->toBe(SupplierCatalogExportStatus::Pending)
        ->and(SupplierCatalogExport::query()->sole()->full_catalog)->toBeTrue();
    Storage::disk('public')->assertMissing('products/old.webp');
});

it('changes nothing unless the admin confirms', function () {
    ProductVariant::factory()->for(Product::factory())->create();

    $this->artisan('catalog:reset', ['--without-backup' => true, '--admin' => $this->admin->id])
        ->expectsConfirmation('Delete the catalog above? It cannot be undone except from the backup.', 'no')
        ->assertSuccessful();

    expect(Product::query()->count())->toBe(1)
        ->and(SupplierCatalogExport::query()->count())->toBe(0);
});
