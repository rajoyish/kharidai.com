<?php

use App\Enums\CatalogChangeSource;
use App\Events\ActiveOfferChanged;
use App\Events\OfferCostChanged;
use App\Events\VariantOffersExhausted;
use App\Models\CatalogAuditLog;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\SupplierOffer;
use App\Services\Procurement\ActiveOfferSelector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function () {
    Event::fake([ActiveOfferChanged::class, OfferCostChanged::class, VariantOffersExhausted::class]);
});

function reselect(ProductVariant $variant): ?SupplierOffer
{
    return app(ActiveOfferSelector::class)->reselect($variant, CatalogChangeSource::Scan);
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
