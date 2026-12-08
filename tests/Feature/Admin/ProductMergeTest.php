<?php

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['is_admin' => true]);
    $this->target = Product::factory()->create(['type' => 'digital', 'title' => 'Example Plus']);
    ProductVariant::factory()->for($this->target)->create(['name' => '1 Month']);

    $this->duplicate = Product::factory()->create([
        'type' => 'digital',
        'title' => 'Example 30D plus no warranty',
        'hidden_description' => 'Log in with the shared account.',
    ]);
    $this->variant = ProductVariant::factory()->for($this->duplicate)->create(['name' => 'Example 30D plus no warranty']);
});

it('moves the duplicate variant into the chosen product under the new name and deletes the duplicate', function () {
    $orderItem = OrderItem::create([
        'order_id' => Order::factory()->create()->id,
        'product_variant_id' => $this->variant->id,
        'price' => 399,
        'purchase_price' => 200,
        'quantity' => 1,
    ]);

    $this->actingAs($this->admin)
        ->post(route('admin.products.merge', $this->duplicate), [
            'target_product_id' => $this->target->id,
            'variants' => [['id' => $this->variant->id, 'name' => '  1 Month,  no warranty ']],
        ])
        ->assertRedirect(route('admin.products.index'))
        ->assertSessionHasNoErrors();

    $variant = $this->variant->fresh();

    expect($variant->product_id)->toBe($this->target->id)
        ->and($variant->name)->toBe('1 Month, no warranty')
        ->and($variant->hidden_description)->toBe('Log in with the shared account.')
        ->and($orderItem->fresh()->product_variant_id)->toBe($variant->id)
        ->and(Product::find($this->duplicate->id))->toBeNull();
});

it('tells the admin when the chosen product already sells a variant with that name', function () {
    $this->actingAs($this->admin)
        ->from(route('admin.products.index'))
        ->post(route('admin.products.merge', $this->duplicate), [
            'target_product_id' => $this->target->id,
            'variants' => [['id' => $this->variant->id, 'name' => '1 month']],
        ])
        ->assertSessionHasErrors(['variants.0.name' => '"Example Plus" already sells a "1 Month" variant, and it is in stock. Delete this duplicate instead, or use another name.']);

    expect($this->variant->fresh()->product_id)->toBe($this->duplicate->id)
        ->and($this->duplicate->fresh())->not->toBeNull();
});

it('says when the clashing variant is out of stock', function () {
    ProductVariant::factory()->for($this->target)->outOfStock()->create(['name' => '1 Month, no warranty']);

    $this->actingAs($this->admin)
        ->post(route('admin.products.merge', $this->duplicate), [
            'target_product_id' => $this->target->id,
            'variants' => [['id' => $this->variant->id, 'name' => '1 Month, no warranty']],
        ])
        ->assertSessionHasErrors(['variants.0.name' => '"Example Plus" already has a "1 Month, no warranty" variant, marked out of stock. Edit that variant instead, or use another name.']);
});

it('refuses a product of another type', function () {
    $physical = Product::factory()->create(['type' => 'physical']);

    $this->actingAs($this->admin)
        ->post(route('admin.products.merge', $this->duplicate), [
            'target_product_id' => $physical->id,
            'variants' => [['id' => $this->variant->id, 'name' => '1 Month, no warranty']],
        ])
        ->assertSessionHasErrors('target_product_id');

    expect($this->variant->fresh()->product_id)->toBe($this->duplicate->id);
});
