<?php

use App\Enums\ImportItemDecision;
use App\Models\ImportBatch;
use App\Models\ImportBatchItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\TermsPreset;
use App\Models\User;
use App\Models\WalletTopUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['is_admin' => true]);
});

/**
 * An import item for a 1-month digital variant that brings no terms of its own.
 *
 * @param  array<string, mixed>  $attributes
 */
function termlessImportItem(array $attributes = []): ImportBatchItem
{
    $supplier = Supplier::factory()->create();
    WalletTopUp::factory()->for($supplier)->create();

    $item = ImportBatchItem::factory()
        ->for(ImportBatch::factory()->for($supplier), 'batch')
        ->create(['decision' => ImportItemDecision::NewProduct, ...$attributes]);

    $item->update(['payload' => [
        ...$item->payload,
        'variant' => ['name' => 'StreamBox - 30D (Link)', 'validity_months' => 1, 'details' => null, 'hidden_description' => null],
    ]]);

    return $item;
}

it('keeps terms presets away from customers', function () {
    $this->actingAs(User::factory()->create(['is_admin' => false]))
        ->get(route('admin.terms-presets.index'))
        ->assertForbidden();
});

it('lists presets with their usage beside the digital variants they can be applied to', function () {
    $preset = TermsPreset::factory()->create();
    ProductVariant::factory()->create(['terms_preset_id' => $preset->id]);
    $ownTerms = ProductVariant::factory()->create(['hidden_description' => '<p>Typed by hand.</p>']);
    ProductVariant::factory()->for(Product::factory()->physical())->create();

    $this->actingAs($this->admin)
        ->get(route('admin.terms-presets.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/TermsPresets/Index')
            ->where('presets.0.variants_count', 1)
            ->has('variants', 2)
            ->where('variants.1.id', $ownTerms->id)
            ->where('variants.1.has_own_terms', true),
        );
});

it('opens the preset a variant form links to for editing', function () {
    $preset = TermsPreset::factory()->create();

    $this->actingAs($this->admin)
        ->get(route('admin.terms-presets.index', ['edit' => $preset->id]))
        ->assertInertia(fn (Assert $page) => $page->where('editPresetId', $preset->id));
});

it('shows a variant form the product details a variant without terms falls back to', function () {
    $product = Product::factory()->create(['hidden_description' => '<p>Household rules apply.</p>']);
    $variant = ProductVariant::factory()->for($product)->create();
    $termless = ProductVariant::factory()->for(Product::factory()->create(['hidden_description' => '<p></p>']))->create();

    $this->actingAs($this->admin)
        ->get(route('admin.products.variants.edit', [$product, $variant]))
        ->assertInertia(fn (Assert $page) => $page->where('productMembersDetails', '<p>Household rules apply.</p>'));

    $this->get(route('admin.products.variants.edit', [$termless->product, $termless]))
        ->assertInertia(fn (Assert $page) => $page->where('productMembersDetails', null));
});

it('refuses a preset whose terms editor was left empty', function () {
    $this->actingAs($this->admin)
        ->post(route('admin.terms-presets.store'), ['name' => 'Blank', 'body' => '<p>&nbsp;</p>'])
        ->assertSessionHasErrors(['body' => 'Write the terms customers will read.']);

    $this->post(route('admin.terms-presets.store'), ['name' => 'Untouched', 'body' => ''])
        ->assertSessionHasErrors(['body' => 'Write the terms customers will read.']);

    expect(TermsPreset::count())->toBe(0);
});

it('rewrites the terms of every linked variant when the preset changes', function () {
    $preset = TermsPreset::factory()->create(['body' => '<p>Old terms.</p>']);
    $linked = ProductVariant::factory()->create(['terms_preset_id' => $preset->id]);
    $ownTerms = ProductVariant::factory()->create(['hidden_description' => '<p>Old terms.</p>']);

    $this->actingAs($this->admin)
        ->put(route('admin.terms-presets.update', $preset), ['name' => $preset->name, 'body' => '<p>New terms.</p>'])
        ->assertRedirect(route('admin.terms-presets.index'));

    expect($linked->fresh()->hidden_description)->toBe('<p>New terms.</p>')
        ->and($ownTerms->fresh()->hidden_description)->toBe('<p>Old terms.</p>');
});

it('leaves the text on its variants when a preset is deleted', function () {
    $preset = TermsPreset::factory()->create(['body' => '<p>Kept terms.</p>']);
    $variant = ProductVariant::factory()->create(['terms_preset_id' => $preset->id]);

    $this->actingAs($this->admin)->delete(route('admin.terms-presets.destroy', $preset))->assertRedirect();

    expect($variant->fresh()->only(['hidden_description', 'terms_preset_id']))
        ->toBe(['hidden_description' => '<p>Kept terms.</p>', 'terms_preset_id' => null]);
});

it('applies a preset to many digital variants at once, skipping other product types', function () {
    $preset = TermsPreset::factory()->create(['body' => '<p>Full warranty.</p>']);
    $digital = ProductVariant::factory()->count(2)->create(['hidden_description' => '<p>Typed by hand.</p>']);
    $physical = ProductVariant::factory()->for(Product::factory()->physical())->create();

    $this->actingAs($this->admin)
        ->post(route('admin.terms-presets.assign', $preset), ['variant_ids' => [...$digital->modelKeys(), $physical->id]])
        ->assertRedirect(route('admin.terms-presets.index'));

    expect(ProductVariant::query()->whereKey($digital->modelKeys())->pluck('hidden_description')->unique()->all())->toBe(['<p>Full warranty.</p>'])
        ->and(ProductVariant::query()->whereKey($digital->modelKeys())->pluck('terms_preset_id')->unique()->all())->toBe([$preset->id])
        ->and($physical->fresh()->only(['hidden_description', 'terms_preset_id']))->toBe(['hidden_description' => null, 'terms_preset_id' => null]);
});

it('takes a picked preset\'s text over whatever the variant form submitted', function () {
    $preset = TermsPreset::factory()->create(['body' => '<p>Preset terms.</p>']);
    $variant = ProductVariant::factory()->create();

    $this->actingAs($this->admin)->patch(route('admin.products.variants.update', [$variant->product, $variant]), [
        'name' => $variant->name,
        'price_npr' => 100,
        'terms_preset_id' => $preset->id,
        'hidden_description' => '<p>Preset terms.</p><p></p>',
    ])->assertRedirect();

    expect($variant->fresh()->only(['hidden_description', 'terms_preset_id']))
        ->toBe(['hidden_description' => '<p>Preset terms.</p>', 'terms_preset_id' => $preset->id]);
});

it('unlinks a variant whose terms are rewritten by hand, so later preset edits leave them alone', function () {
    $preset = TermsPreset::factory()->create(['body' => '<p>Preset terms.</p>']);
    $variant = ProductVariant::factory()->create(['terms_preset_id' => $preset->id]);

    $variant->update(['in_stock' => false]);
    expect($variant->fresh()->terms_preset_id)->toBe($preset->id);

    // The admin Telegram bot and merges write the column directly like this.
    $variant->update(['hidden_description' => '<p>Custom terms.</p>']);
    $preset->update(['body' => '<p>Changed preset.</p>']);

    expect($variant->fresh()->only(['hidden_description', 'terms_preset_id']))
        ->toBe(['hidden_description' => '<p>Custom terms.</p>', 'terms_preset_id' => null]);
});

it('fills an imported variant\'s missing terms from the most specific matching rule', function () {
    TermsPreset::factory()->forValidity(1)->create(['body' => '<p>30-day warranty.</p>']);
    $specific = TermsPreset::factory()->forValidity(1)->forNameContaining('(link)')->create(['body' => '<p>Activation link.</p>']);
    TermsPreset::factory()->forValidity(12)->create();
    $item = termlessImportItem();

    $this->actingAs($this->admin)->post(route('admin.imports.apply', $item->batch))->assertRedirect();

    expect(ProductVariant::query()->sole()->only(['hidden_description', 'terms_preset_id']))
        ->toBe(['hidden_description' => '<p>Activation link.</p>', 'terms_preset_id' => $specific->id]);
});

it('keeps an imported variant\'s own terms, even when a rule matches', function () {
    TermsPreset::factory()->forValidity(1)->create();
    $item = termlessImportItem();
    $item->update(['payload' => [...$item->payload, 'variant' => [...$item->payload['variant'], 'hidden_description' => 'Written by the supplier.']]]);

    $this->actingAs($this->admin)->post(route('admin.imports.apply', $item->batch))->assertRedirect();

    expect(ProductVariant::query()->sole()->only(['hidden_description', 'terms_preset_id']))
        ->toBe(['hidden_description' => '<p>Written by the supplier.</p>', 'terms_preset_id' => null]);
});

it('assigns no preset to a product whose own members-only details would be hidden by it', function () {
    TermsPreset::factory()->forValidity(1)->create();
    $product = Product::factory()->create(['hidden_description' => '<p>Household rules apply.</p>']);
    $item = termlessImportItem(['decision' => ImportItemDecision::NewVariant, 'target_product_id' => $product->id]);

    $this->actingAs($this->admin)->post(route('admin.imports.apply', $item->batch))->assertRedirect();

    expect($product->variants()->sole()->only(['hidden_description', 'terms_preset_id']))
        ->toBe(['hidden_description' => null, 'terms_preset_id' => null]);
});
