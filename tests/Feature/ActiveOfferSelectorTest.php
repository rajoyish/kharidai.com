<?php

use App\Enums\CatalogChangeSource;
use App\Enums\StockSync;
use App\Events\ActiveOfferChanged;
use App\Events\OfferCostChanged;
use App\Events\VariantOffersExhausted;
use App\Events\VariantOffersRestocked;
use App\Models\CatalogAuditLog;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\SupplierOffer;
use App\Services\Procurement\ActiveOfferSelector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function () {
    Event::fake([ActiveOfferChanged::class, OfferCostChanged::class, VariantOffersExhausted::class, VariantOffersRestocked::class]);
});

function reselect(ProductVariant $variant, StockSync $stockSync = StockSync::AlertOnly): ?SupplierOffer
{
    return app(ActiveOfferSelector::class)->reselect($variant, CatalogChangeSource::Scan, null, $stockSync);
}

it('buys from the cheapest offer in stock without touching the selling price', function () {
    $variant = ProductVariant::factory()->create(['price_npr' => 1500]);
    SupplierOffer::factory()->for($variant, 'variant')->create(['cost_credits' => '5.00000000']);
    $cheapest = SupplierOffer::factory()->for($variant, 'variant')->create(['cost_credits' => '4.50000000']);

    $winner = reselect($variant);

    expect($winner->is($cheapest))->toBeTrue();
    $variant->refresh();
    expect($variant->supplier_id)->toBe($cheapest->supplier_id)
        ->and($variant->supplier_cost_credits)->toBe('4.50000000')
        ->and($variant->price_npr)->toBe(1500.0);
    Event::assertDispatched(ActiveOfferChanged::class, fn (ActiveOfferChanged $event) => $event->offer->is($cheapest) && $event->previousSupplierId === null);
    $this->assertDatabaseHas('catalog_audit_logs', [
        'auditable_id' => $variant->id,
        'action' => 'active_offer_changed',
        'source' => CatalogChangeSource::Scan->value,
    ]);
});

it('skips a cheaper offer that is out of stock', function () {
    $variant = ProductVariant::factory()->create();
    SupplierOffer::factory()->for($variant, 'variant')->outOfStock()->create(['cost_credits' => '1.00000000']);
    $inStock = SupplierOffer::factory()->for($variant, 'variant')->create(['cost_credits' => '3.00000000']);

    expect(reselect($variant)->is($inStock))->toBeTrue();
});

it('keeps a pinned offer even when it is dearer and out of stock', function () {
    $variant = ProductVariant::factory()->create();
    SupplierOffer::factory()->for($variant, 'variant')->create(['cost_credits' => '1.00000000']);
    $pinned = SupplierOffer::factory()->for($variant, 'variant')->outOfStock()->create(['cost_credits' => '9.00000000']);
    $variant->forceFill(['pinned_supplier_offer_id' => $pinned->id])->save();

    expect(reselect($variant)->is($pinned))->toBeTrue()
        ->and($variant->refresh()->supplier_id)->toBe($pinned->supplier_id);
});

it('breaks a price tie in favour of the older offer', function () {
    $variant = ProductVariant::factory()->create();
    $older = SupplierOffer::factory()->for($variant, 'variant')->create(['cost_credits' => '2.00000000']);
    SupplierOffer::factory()->for($variant, 'variant')->create(['cost_credits' => '2.00000000']);

    expect(reselect($variant)->is($older))->toBeTrue();
});

it('announces a cost change when the same supplier reprices', function () {
    $supplier = Supplier::factory()->create();
    $variant = ProductVariant::factory()->create(['supplier_id' => $supplier->id, 'supplier_cost_credits' => '2.00000000']);
    SupplierOffer::factory()->for($variant, 'variant')->for($supplier)->create(['cost_credits' => '2.50000000']);

    reselect($variant);

    Event::assertDispatched(OfferCostChanged::class, fn (OfferCostChanged $event) => $event->previousCostCredits === '2.00000000');
    Event::assertNotDispatched(ActiveOfferChanged::class);
});

it('alerts and keeps the current supplier when no offer is in stock', function () {
    $supplier = Supplier::factory()->create();
    $variant = ProductVariant::factory()->create(['supplier_id' => $supplier->id, 'supplier_cost_credits' => '2.00000000']);
    SupplierOffer::factory()->for($variant, 'variant')->outOfStock()->create();

    expect(reselect($variant))->toBeNull();

    expect($variant->refresh()->supplier_id)->toBe($supplier->id);
    Event::assertDispatched(VariantOffersExhausted::class);
    expect(CatalogAuditLog::query()->count())->toBe(0);
});

it('stays quiet about exhausted offers for a variant already out of stock', function () {
    $variant = ProductVariant::factory()->outOfStock()->create();
    SupplierOffer::factory()->for($variant, 'variant')->outOfStock()->create();

    reselect($variant);

    Event::assertNotDispatched(VariantOffersExhausted::class);
});

it('leaves a hand-assigned supplier alone when the variant has no offers', function () {
    $supplier = Supplier::factory()->create();
    $variant = ProductVariant::factory()->create(['supplier_id' => $supplier->id, 'supplier_cost_credits' => '2.00000000']);

    expect(reselect($variant))->toBeNull()
        ->and($variant->refresh()->supplier_id)->toBe($supplier->id);
    Event::assertNothingDispatched();
});

it('records nothing when the winning offer is already active', function () {
    $offer = SupplierOffer::factory()->create(['cost_credits' => '2.00000000']);
    $offer->variant->update(['supplier_id' => $offer->supplier_id, 'supplier_cost_credits' => '2.00000000']);

    reselect($offer->variant);

    Event::assertNothingDispatched();
    expect(CatalogAuditLog::query()->count())->toBe(0);
});

it('marks a variant out of stock on its own once no supplier has it, and unlists a product with nothing left', function () {
    $variant = ProductVariant::factory()->create();
    SupplierOffer::factory()->for($variant, 'variant')->for(Supplier::factory()->verified())->outOfStock()->create();

    reselect($variant, StockSync::Apply);

    $variant->refresh();
    expect($variant->in_stock)->toBeFalse()
        ->and($variant->auto_out_of_stock_at)->not->toBeNull()
        ->and($variant->product->refresh()->has_variant_in_stock)->toBeFalse();
    Event::assertDispatched(VariantOffersExhausted::class, fn (VariantOffersExhausted $event) => $event->wasApplied);
    $this->assertDatabaseHas('catalog_audit_logs', [
        'auditable_id' => $variant->id,
        'action' => 'variant_marked_out_of_stock',
        'source' => CatalogChangeSource::Scan->value,
    ]);
});

it('keeps a variant on sale while any supplier still has it', function () {
    $variant = ProductVariant::factory()->create();
    SupplierOffer::factory()->for($variant, 'variant')->for(Supplier::factory()->verified())->outOfStock()->create();
    SupplierOffer::factory()->for($variant, 'variant')->create();

    reselect($variant, StockSync::Apply);

    expect($variant->refresh()->in_stock)->toBeTrue();
    Event::assertNotDispatched(VariantOffersExhausted::class);
});

it('marks a variant pinned to a sold-out offer out of stock when no other supplier has it', function () {
    $variant = ProductVariant::factory()->create();
    $pinned = SupplierOffer::factory()->for($variant, 'variant')->for(Supplier::factory()->verified())->outOfStock()->create();
    $variant->forceFill(['pinned_supplier_offer_id' => $pinned->id])->save();

    expect(reselect($variant, StockSync::Apply)->is($pinned))->toBeTrue()
        ->and($variant->refresh()->in_stock)->toBeFalse();
});

it('only alerts about a sell-out when allowed to restock alone', function () {
    $variant = ProductVariant::factory()->create();
    SupplierOffer::factory()->for($variant, 'variant')->for(Supplier::factory()->verified())->outOfStock()->create();

    reselect($variant, StockSync::RestockOnly);

    expect($variant->refresh()->in_stock)->toBeTrue();
    Event::assertDispatched(VariantOffersExhausted::class, fn (VariantOffersExhausted $event) => ! $event->wasApplied);
});

it('restocks a variant a scan took down once a verified supplier has it again', function () {
    $variant = ProductVariant::factory()->autoOutOfStock()->create();
    $offer = SupplierOffer::factory()->for($variant, 'variant')->for(Supplier::factory()->verified())->create();

    reselect($variant, StockSync::RestockOnly);

    $variant->refresh();
    expect($variant->in_stock)->toBeTrue()
        ->and($variant->auto_out_of_stock_at)->toBeNull();
    Event::assertDispatched(VariantOffersRestocked::class, fn (VariantOffersRestocked $event) => $event->wasApplied && $event->offer->is($offer));
    $this->assertDatabaseHas('catalog_audit_logs', ['auditable_id' => $variant->id, 'action' => 'variant_restocked']);
});

it('only alerts about a restock it may not apply', function (string $case) {
    $variant = ProductVariant::factory()->state($case === 'admin took it down' ? ['in_stock' => false] : ['in_stock' => false, 'auto_out_of_stock_at' => now()])->create();
    $supplier = $case === 'unverified supplier' ? Supplier::factory() : Supplier::factory()->verified();
    SupplierOffer::factory()->for($variant, 'variant')->for($supplier)->create();

    reselect($variant, $case === 'alert only' ? StockSync::AlertOnly : StockSync::Apply);

    expect($variant->refresh()->in_stock)->toBeFalse();
    Event::assertDispatched(VariantOffersRestocked::class, fn (VariantOffersRestocked $event) => ! $event->wasApplied);
})->with(['admin took it down', 'unverified supplier', 'alert only']);

it('forgets that a scan took a variant down once an admin changes its stock', function () {
    $variant = ProductVariant::factory()->autoOutOfStock()->create();

    $variant->update(['in_stock' => true]);
    $variant->update(['in_stock' => false]);

    expect($variant->refresh()->auto_out_of_stock_at)->toBeNull();
});
