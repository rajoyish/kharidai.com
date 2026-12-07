<?php

use App\Enums\CatalogChangeSource;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\SupplierOffer;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

function offerRoute(string $name, ProductVariant $variant, ?SupplierOffer $offer = null): string
{
    return route("admin.products.variants.offers.{$name}", array_filter([
        'product' => $variant->product,
        'variant' => $variant,
        'supplierOffer' => $offer,
    ]));
}

it('adds an offer and buys from it while keeping the selling price', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $variant = ProductVariant::factory()->create(['price_npr' => 1200]);
    $supplier = Supplier::factory()->create();

    $response = $this->actingAs($admin)->post(offerRoute('store', $variant), [
        'supplier_id' => $supplier->id,
        'supplier_item_name' => 'Netflix 1M',
        'cost_credits' => '3.25',
        'in_stock' => true,
    ]);

    $response->assertRedirect()->assertSessionHas('inertia.flash_data.toast', ['type' => 'success', 'message' => 'Offer added.']);
    $variant->refresh();
    expect($variant->supplier_id)->toBe($supplier->id)
        ->and($variant->supplier_cost_credits)->toBe('3.25000000')
        ->and($variant->price_npr)->toBe(1200.0);
    $this->assertDatabaseHas('catalog_audit_logs', [
        'auditable_id' => $variant->id,
        'source' => CatalogChangeSource::AdminPanel->value,
        'user_id' => $admin->id,
    ]);
});

it('rejects a second offer from the same supplier for one variant', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $offer = SupplierOffer::factory()->create();

    $response = $this->actingAs($admin)->post(offerRoute('store', $offer->variant), [
        'supplier_id' => $offer->supplier_id,
        'supplier_item_name' => 'Duplicate',
        'cost_credits' => '1',
        'in_stock' => true,
    ]);

    $response->assertSessionHasErrors(['supplier_id' => 'This supplier already has an offer for this variant.']);
    expect(SupplierOffer::query()->count())->toBe(1);
});

it('switches to the next cheapest offer when the active one runs out', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $variant = ProductVariant::factory()->create();
    $cheapest = SupplierOffer::factory()->for($variant, 'variant')->create(['cost_credits' => '1.00000000']);
    $next = SupplierOffer::factory()->for($variant, 'variant')->create(['cost_credits' => '2.00000000']);

    $this->actingAs($admin)->patch(offerRoute('update', $variant, $cheapest), [
        'supplier_id' => $cheapest->supplier_id,
        'supplier_item_name' => $cheapest->supplier_item_name,
        'cost_credits' => '1.00000000',
        'in_stock' => false,
    ]);

    expect($variant->refresh()->supplier_id)->toBe($next->supplier_id);
});

it('pins a dearer offer and returns to the cheapest when unpinned', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $variant = ProductVariant::factory()->create();
    $cheapest = SupplierOffer::factory()->for($variant, 'variant')->create(['cost_credits' => '1.00000000']);
    $dearer = SupplierOffer::factory()->for($variant, 'variant')->create(['cost_credits' => '5.00000000']);

    $this->actingAs($admin)->put(offerRoute('pin', $variant, $dearer))->assertRedirect();

    expect($variant->refresh()->supplier_id)->toBe($dearer->supplier_id);

    $this->actingAs($admin)->delete(offerRoute('unpin', $variant))->assertRedirect();

    expect($variant->refresh()->supplier_id)->toBe($cheapest->supplier_id)
        ->and($variant->pinned_supplier_offer_id)->toBeNull();
});

it('returns 404 for an offer that belongs to another variant', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $variant = ProductVariant::factory()->create();
    $foreignOffer = SupplierOffer::factory()->create();

    $this->actingAs($admin)->put(offerRoute('pin', $variant, $foreignOffer))->assertNotFound();

    expect($variant->refresh()->pinned_supplier_offer_id)->toBeNull();
});

it('forbids non-admins from changing offers', function () {
    $offer = SupplierOffer::factory()->create();

    $this->actingAs(User::factory()->create(['is_admin' => false]))
        ->delete(offerRoute('destroy', $offer->variant, $offer))
        ->assertForbidden();

    $this->assertModelExists($offer);
});

it('lists offers cheapest first on the pricing page with the active and pinned ones marked', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $variant = ProductVariant::factory()->create();
    $dearer = SupplierOffer::factory()->for($variant, 'variant')->outOfStock()->create(['cost_credits' => '5.00000000']);
    $cheapest = SupplierOffer::factory()->for($variant, 'variant')->create(['cost_credits' => '1.00000000']);
    $this->actingAs($admin)->put(offerRoute('pin', $variant, $dearer));

    $response = $this->actingAs($admin)->get(route('admin.products.variants.pricing.show', ['product' => $variant->product, 'variant' => $variant]));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('offers.0.id', $cheapest->id)
        ->where('offers.0.is_active', false)
        ->where('offers.1.id', $dearer->id)
        ->where('offers.1.is_active', true)
        ->where('offers.1.is_pinned', true));
});

it('shows no active offer when the only unpinned supplier is sold out', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $offer = SupplierOffer::factory()->outOfStock()->create(['cost_credits' => '2.00']);
    $variant = $offer->variant;
    $variant->update(['supplier_id' => $offer->supplier_id, 'supplier_cost_credits' => $offer->cost_credits]);

    $response = $this->actingAs($admin)->get(route('admin.products.variants.pricing.show', ['product' => $variant->product, 'variant' => $variant]));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('offers', 1)
        ->where('offers.0.is_active', false));
});
