<?php

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

it('unlists a product once every variant is out of stock', function () {
    $product = Product::factory()->physical()->create();
    $variant = ProductVariant::factory()->for($product)->create();

    $variant->update(['in_stock' => false]);

    expect($product->refresh()->has_variant_in_stock)->toBeFalse();
    $this->get(route('products.show', $product))->assertNotFound();
});

it('relists a product when one of its variants is restocked', function () {
    $product = Product::factory()->physical()->create();
    $variant = ProductVariant::factory()->for($product)->outOfStock()->create();

    $variant->update(['in_stock' => true]);

    expect($product->refresh()->has_variant_in_stock)->toBeTrue();
    $this->get(route('products.show', $product))->assertOk();
});

it('keeps a product listed while any variant is in stock and marks the others', function () {
    $product = Product::factory()->physical()->create();
    $inStock = ProductVariant::factory()->for($product)->create();
    $soldOut = ProductVariant::factory()->for($product)->outOfStock()->create();

    $response = $this->get(route('products.show', $product));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('product.variants', fn ($variants) => collect($variants)->pluck('in_stock', 'id')->all() === [
            $inStock->id => true,
            $soldOut->id => false,
        ]));
});

it('counts a product with no variants left as stocked', function () {
    $product = Product::factory()->physical()->create();
    $variant = ProductVariant::factory()->for($product)->outOfStock()->create();

    $variant->delete();

    expect($product->refresh()->has_variant_in_stock)->toBeTrue();
});

it('keeps a product hidden by the manual stock switch even with stocked variants', function () {
    $product = Product::factory()->physical()->create(['in_stock' => false]);
    ProductVariant::factory()->for($product)->create();

    $this->get(route('products.show', $product))->assertNotFound();
});

it('refuses to add an out of stock variant to the cart', function () {
    $user = User::factory()->create();
    $product = Product::factory()->physical()->create();
    ProductVariant::factory()->for($product)->create();
    $soldOut = ProductVariant::factory()->for($product)->outOfStock()->create();

    $this->actingAs($user)->post(route('cart.add'), ['product_variant_id' => $soldOut->id, 'quantity' => 1]);

    $this->assertDatabaseMissing('cart_items', ['product_variant_id' => $soldOut->id]);
});

it('marks a cart line unavailable when its variant goes out of stock', function () {
    $user = User::factory()->create();
    $cart = Cart::factory()->for($user)->create();
    $item = CartItem::factory()->for($cart)->create();
    ProductVariant::factory()->for($item->productVariant->product)->create();

    $item->productVariant->update(['in_stock' => false]);

    $this->actingAs($user)->get(route('cart.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('cart.items.0.is_available', false)
            ->where('hasUnavailableItems', true));
});

it('refuses the order when a variant goes out of stock during checkout', function () {
    Notification::fake();
    Mail::fake();
    $user = User::factory()->create();
    $cart = Cart::factory()->for($user)->create();
    $item = CartItem::factory()->for($cart)->create();
    ProductVariant::factory()->for($item->productVariant->product)->create();
    Event::listen(TransactionBeginning::class, function () use ($item): void {
        ProductVariant::query()->whereKey($item->product_variant_id)->update(['in_stock' => false]);
    });

    $response = $this->actingAs($user)->post(route('checkout.process'), ['additional_data' => 'test note']);

    $response->assertRedirect(route('cart.index'))
        ->assertSessionHas('inertia.flash_data.toast.type', 'error');
    expect(Order::query()->count())->toBe(0);
    Notification::assertNothingSent();
});
