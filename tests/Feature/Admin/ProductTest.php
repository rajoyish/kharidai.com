<?php

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['is_admin' => true]);
});

it('can list products', function () {
    Product::factory()->count(3)->create();

    $response = $this->actingAs($this->admin)->get('/admin/products');

    $response->assertSuccessful();
});

it('filters products by type', function () {
    $digital = Product::factory()->create(['type' => 'digital']);
    $physical = Product::factory()->create(['type' => 'physical']);

    $response = $this->actingAs($this->admin)->get('/admin/products?type=digital');

    $response->assertSuccessful();
    $response->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Products/Index')
        ->where('filters.type', 'digital')
        ->has('products.data', 1)
        ->where('products.data.0.id', $digital->id),
    );

    expect($physical->type->value)->toBe('physical');
});

it('ignores an invalid product type filter', function () {
    Product::factory()->count(2)->create();

    $response = $this->actingAs($this->admin)->get('/admin/products?type=bogus');

    $response->assertSuccessful();
    $response->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Products/Index')
        ->where('filters.type', null)
        ->has('products.data', 2),
    );
});

it('shows catalog stats for the selected product type', function () {
    $category = Category::factory()->create();

    Product::factory()->create()->categories()->attach($category);
    Product::factory()->hidden()->create();
    Product::factory()->create(['in_stock' => false]);
    ProductVariant::factory()->count(2)->for(Product::factory())->create(['in_stock' => false]);
    Product::factory()->physical()->count(2)->create();

    $this->actingAs($this->admin)
        ->get('/admin/products?type=digital&search=nothing-matches')
        ->assertInertia(fn (Assert $page) => $page
            ->has('products.data', 0)
            ->where('stats.total', 4)
            ->where('stats.listed', 1)
            ->where('stats.out_of_stock', 2)
            ->where('stats.hidden', 1)
            ->where('stats.uncategorized', 3)
            ->where('stats.variants', 2),
        );

    $this->get('/admin/products?type=all')
        ->assertInertia(fn (Assert $page) => $page->where('stats.total', 6));
});

it('counts the products added in each of the last eight months', function () {
    $this->travelTo('2026-12-10 12:00:00');

    Product::factory()->count(2)->create(['created_at' => '2026-12-01 09:00:00']);
    Product::factory()->create(['created_at' => '2026-10-31 23:00:00']);
    Product::factory()->create(['created_at' => '2026-04-30 23:59:59']);
    Product::factory()->physical()->create(['created_at' => '2026-12-02 09:00:00']);

    $this->actingAs($this->admin)
        ->get('/admin/products?type=digital')
        ->assertInertia(fn (Assert $page) => $page
            ->has('stats.added_by_month', 8)
            ->where('stats.added_by_month.0', ['month' => '2026-05', 'label' => 'May 2026', 'count' => 0])
            ->where('stats.added_by_month.5.count', 1)
            ->where('stats.added_by_month.7', ['month' => '2026-12', 'label' => 'Dec 2026', 'count' => 2]),
        );
});

it('paginates the product list', function () {
    Product::factory()->count(26)->create();

    $this->actingAs($this->admin)
        ->get('/admin/products?type=all&page=2')
        ->assertInertia(fn (Assert $page) => $page
            ->has('products.data', 1)
            ->where('products.total', 26)
            ->where('stats.total', 26),
        );
});

it('applies a batch action to every selected product', function (string $action, string $attribute, bool $expected) {
    $selected = Product::factory()->count(2)->create([$attribute => ! $expected]);
    $untouched = Product::factory()->create([$attribute => ! $expected]);

    $this->actingAs($this->admin)
        ->from('/admin/products?type=all')
        ->post('/admin/products/batch', ['action' => $action, 'ids' => $selected->modelKeys()])
        ->assertRedirect('/admin/products?type=all');

    $selected->each(fn (Product $product) => expect($product->fresh()->{$attribute})->toBe($expected));
    expect($untouched->fresh()->{$attribute})->toBe(! $expected);
})->with([
    'show' => ['show', 'is_visible', true],
    'hide' => ['hide', 'is_visible', false],
    'in stock' => ['in_stock', 'in_stock', true],
    'out of stock' => ['out_of_stock', 'in_stock', false],
]);

it('batch deletes selected products but keeps those in an order', function () {
    $deletable = Product::factory()->count(2)->create();
    $ordered = ProductVariant::factory()->create();
    OrderItem::factory()->for(Order::factory())->create(['product_variant_id' => $ordered->id]);

    $this->actingAs($this->admin)
        ->post('/admin/products/batch', [
            'action' => 'delete',
            'ids' => [...$deletable->modelKeys(), $ordered->product_id],
        ])
        ->assertRedirect()
        ->assertInertiaFlash('toast.type', 'warning');

    $deletable->each(fn (Product $product) => $this->assertModelMissing($product));
    $this->assertDatabaseHas('products', ['id' => $ordered->product_id]);
});

it('rejects an unknown batch action', function () {
    $product = Product::factory()->create();

    $this->actingAs($this->admin)
        ->post('/admin/products/batch', ['action' => 'publish', 'ids' => [$product->id]])
        ->assertSessionHasErrors('action');
});

it('restores the remembered product type filter when revisiting the list', function () {
    $this->actingAs($this->admin)->get('/admin/products?type=digital')->assertSuccessful();

    $this->get('/admin/products')->assertRedirect('/admin/products?type=digital');
});

it('does not redirect a search made without a type filter', function () {
    $this->actingAs($this->admin)->get('/admin/products?type=digital');

    $this->get('/admin/products?search=netflix')->assertSuccessful();
});

it('forgets the remembered product type filter when all types are chosen', function () {
    $this->actingAs($this->admin)->get('/admin/products?type=digital');

    $this->get('/admin/products?type=all')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page->where('filters.type', null));

    $this->get('/admin/products')->assertSuccessful();
});

it('can create a product', function () {
    $response = $this->actingAs($this->admin)->post('/admin/products', [
        'title' => 'New Product',
        'description' => 'Test description',
        'in_stock' => true,
    ]);

    $response->assertRedirect();
    $this->assertDatabaseHas('products', [
        'title' => 'New Product',
        'in_stock' => true,
    ]);
});

it('assigns multiple categories to a product on create', function () {
    $categories = Category::factory()->count(2)->create();

    $response = $this->actingAs($this->admin)->post('/admin/products', [
        'title' => 'Multi Category Product',
        'description' => 'Test description',
        'in_stock' => true,
        'category_ids' => $categories->pluck('id')->all(),
    ]);

    $response->assertRedirect();

    $product = Product::where('title', 'Multi Category Product')->firstOrFail();

    expect($product->categories->pluck('id')->all())
        ->toEqualCanonicalizing($categories->pluck('id')->all());
});

it('syncs categories when a product is updated', function () {
    $original = Category::factory()->create();
    $replacement = Category::factory()->create();
    $product = Product::factory()->hasAttached($original)->create();

    $response = $this->actingAs($this->admin)->patch('/admin/products/'.$product->slug, [
        'title' => $product->title,
        'description' => 'Updated description',
        'in_stock' => true,
        'category_ids' => [$replacement->id],
    ]);

    $response->assertRedirect();

    expect($product->fresh()->categories->pluck('id')->all())
        ->toEqual([$replacement->id]);
});

it('can update a product', function () {
    $product = Product::factory()->create(['title' => 'Old Product']);

    $response = $this->actingAs($this->admin)->patch('/admin/products/'.$product->slug, [
        'title' => 'Updated Product',
        'description' => 'Updated description',
        'in_stock' => false,
    ]);

    $response->assertRedirect();
    $this->assertDatabaseHas('products', [
        'id' => $product->id,
        'title' => 'Updated Product',
        'in_stock' => false,
    ]);
});

it('links the saved product on the storefront from its toast', function () {
    $product = Product::factory()->create();
    ProductVariant::factory()->for($product)->create();

    $this->actingAs($this->admin)
        ->patch(route('admin.products.update', $product), ['title' => 'Updated Product', 'in_stock' => true])
        ->assertSessionHas('inertia.flash_data.toast', [
            'type' => 'success',
            'message' => 'Product updated successfully.',
            'action' => ['label' => 'View on storefront', 'url' => route('products.show', $product->fresh())],
        ]);
});

it('leaves the storefront link off the toast while the product is hidden', function () {
    $product = Product::factory()->hidden()->create();

    $this->actingAs($this->admin)
        ->patch(route('admin.products.update', $product), ['title' => $product->title, 'is_visible' => false])
        ->assertSessionHas('inertia.flash_data.toast', ['type' => 'success', 'message' => 'Product updated successfully.']);
});

it('preserves product image when updating without a new image', function () {
    Storage::fake('public');

    $oldImagePath = 'products/old-product.jpg';
    Storage::disk('public')->put($oldImagePath, 'old image');
    $product = Product::factory()->create([
        'image' => $oldImagePath,
        'title' => 'Old Product',
    ]);

    $response = $this->actingAs($this->admin)->patch('/admin/products/'.$product->slug, [
        'title' => 'Updated Product',
        'description' => 'Updated description',
        'image' => null,
        'in_stock' => false,
    ]);

    $response->assertRedirect();

    $product->refresh();

    expect($product->image)->toBe($oldImagePath);
    Storage::disk('public')->assertExists($oldImagePath);
});

it('replaces product image and deletes the old image when a new image is uploaded', function () {
    Storage::fake('public');

    $oldImagePath = 'products/old-product.jpg';
    Storage::disk('public')->put($oldImagePath, 'old image');
    $product = Product::factory()->create([
        'image' => $oldImagePath,
        'title' => 'Old Product',
    ]);
    $newImage = UploadedFile::fake()->image('new-product.jpg');

    $response = $this->actingAs($this->admin)->patch('/admin/products/'.$product->slug, [
        'title' => 'Updated Product',
        'description' => 'Updated description',
        'image' => $newImage,
        'in_stock' => false,
    ]);

    $response->assertRedirect();

    $product->refresh();

    expect($product->image)
        ->not->toBe($oldImagePath)
        ->and($product->image)->toStartWith('products/');

    Storage::disk('public')->assertMissing($oldImagePath);
    Storage::disk('public')->assertExists($product->image);
});

it('can delete a product', function () {
    $product = Product::factory()->create();

    $response = $this->actingAs($this->admin)->delete('/admin/products/'.$product->slug);

    $response->assertRedirect(route('admin.products.index'));
    $this->followingRedirects()->get(route('admin.products.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->hasFlash('toast', ['type' => 'success', 'message' => 'Product deleted successfully.']),
        );
    $this->assertDatabaseMissing('products', [
        'id' => $product->id,
    ]);
});

it('can delete a product with variants', function () {
    $product = Product::factory()->create();
    $variant = ProductVariant::factory()->create(['product_id' => $product->id]);

    $response = $this->actingAs($this->admin)->delete('/admin/products/'.$product->slug);

    $response->assertRedirect(route('admin.products.index'));
    $this->assertDatabaseMissing('products', [
        'id' => $product->id,
    ]);
    $this->assertDatabaseMissing('product_variants', [
        'id' => $variant->id,
    ]);
});

it('keeps ordered catalog entries and their images when an admin tries to delete them', function (string $entry) {
    Storage::fake('public');
    $product = Product::factory()->create(['image' => 'products/ordered.png']);
    $product->galleries()->create(['image_path' => 'galleries/ordered.png', 'sort_order' => 0]);
    Storage::disk('public')->put($product->image, 'product image');
    Storage::disk('public')->put('galleries/ordered.png', 'gallery image');

    $order = orderFor(User::factory()->create(), $product);
    $item = $order->items()->sole();
    $order->delete(); // The order can still be restored.

    $url = $entry === 'product'
        ? route('admin.products.destroy', $product)
        : route('admin.products.variants.destroy', [$product, $item->product_variant_id]);
    $this->actingAs($this->admin)->delete($url)
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.toast.type', 'error');

    $this->assertModelExists($product);
    $this->assertModelExists($item);
    $this->assertDatabaseHas('product_variants', ['id' => $item->product_variant_id]);
    Storage::disk('public')->assertExists([$product->image, 'galleries/ordered.png']);
})->with(['product', 'variant']);

it('can toggle product stock status', function () {
    $product = Product::factory()->create(['in_stock' => true]);

    $response = $this->actingAs($this->admin)->patch('/admin/products/'.$product->slug.'/toggle-stock');

    $response->assertRedirect();
    $this->assertDatabaseHas('products', [
        'id' => $product->id,
        'in_stock' => false,
    ]);
});

it('can create a product with new galleries', function () {
    Storage::fake('public');

    $response = $this->actingAs($this->admin)->post('/admin/products', [
        'title' => 'Product With Gallery',
        'description' => 'Test description',
        'in_stock' => true,
        'update_galleries' => 1,
        'new_galleries' => [
            UploadedFile::fake()->image('gallery1.jpg'),
            UploadedFile::fake()->image('gallery2.jpg'),
        ],
        'gallery_orders' => ['new:0', 'new:1'],
    ]);

    $response->assertRedirect();
    $this->assertDatabaseHas('products', [
        'title' => 'Product With Gallery',
    ]);

    $product = Product::where('title', 'Product With Gallery')->first();
    expect($product->galleries)->toHaveCount(2);
});

it('enforces total gallery limit of 6 on create', function () {
    Storage::fake('public');

    $response = $this->actingAs($this->admin)->post('/admin/products', [
        'title' => 'Product With Gallery',
        'description' => 'Test description',
        'in_stock' => true,
        'new_galleries' => [
            UploadedFile::fake()->image('gallery1.jpg'),
            UploadedFile::fake()->image('gallery2.jpg'),
            UploadedFile::fake()->image('gallery3.jpg'),
            UploadedFile::fake()->image('gallery4.jpg'),
            UploadedFile::fake()->image('gallery5.jpg'),
            UploadedFile::fake()->image('gallery6.jpg'),
            UploadedFile::fake()->image('gallery7.jpg'),
        ],
        'gallery_orders' => ['new:0', 'new:1', 'new:2', 'new:3', 'new:4', 'new:5', 'new:6'],
    ]);

    $response->assertSessionHasErrors('new_galleries');
    $this->assertDatabaseMissing('products', [
        'title' => 'Product With Gallery',
    ]);
});

it('can update a product with galleries and delete removed ones safely', function () {
    Storage::fake('public');

    $product = Product::factory()->create();
    $gallery1 = $product->galleries()->create([
        'image_path' => 'products/gallery/1.jpg',
        'sort_order' => 0,
    ]);
    $gallery2 = $product->galleries()->create([
        'image_path' => 'products/gallery/2.jpg',
        'sort_order' => 1,
    ]);

    Storage::disk('public')->put('products/gallery/1.jpg', 'content');
    Storage::disk('public')->put('products/gallery/2.jpg', 'content');

    $response = $this->actingAs($this->admin)->patch('/admin/products/'.$product->slug, [
        'title' => 'Updated Product',
        'description' => 'Updated description',
        'in_stock' => true,
        'update_galleries' => 1,
        'existing_galleries' => [$gallery1->id],
        'new_galleries' => [
            UploadedFile::fake()->image('gallery3.jpg'),
        ],
        'gallery_orders' => ['existing:'.$gallery1->id, 'new:0'],
    ]);

    $response->assertRedirect();

    $product->refresh();
    expect($product->galleries)->toHaveCount(2);

    // Check old file deleted
    Storage::disk('public')->assertMissing('products/gallery/2.jpg');
    // Check kept file exists
    Storage::disk('public')->assertExists('products/gallery/1.jpg');
});

it('stores the manually entered seo fields when creating a product', function () {
    $response = $this->actingAs($this->admin)->post('/admin/products', [
        'title' => 'SEO Product',
        'description' => 'Test description',
        'in_stock' => true,
        'image_alt' => 'A product photographed on a white background',
        'seo_title' => 'Buy SEO Product Online',
        'seo_description' => 'Hand-written snippet for search engines.',
    ]);

    $response->assertRedirect();
    $this->assertDatabaseHas('products', [
        'title' => 'SEO Product',
        'image_alt' => 'A product photographed on a white background',
        'seo_title' => 'Buy SEO Product Online',
        'seo_description' => 'Hand-written snippet for search engines.',
    ]);
});

it('updates the manually entered seo fields', function () {
    $product = Product::factory()->create(['seo_title' => 'Old title']);

    $response = $this->actingAs($this->admin)->patch('/admin/products/'.$product->slug, [
        'title' => $product->title,
        'description' => 'Updated description',
        'in_stock' => true,
        'image_alt' => 'Updated alt text',
        'seo_title' => 'New title',
        'seo_description' => 'New description',
    ]);

    $response->assertRedirect();

    $product->refresh();
    expect($product->image_alt)->toBe('Updated alt text')
        ->and($product->seo_title)->toBe('New title')
        ->and($product->seo_description)->toBe('New description');
});

it('rejects an seo description longer than 500 characters', function () {
    $response = $this->actingAs($this->admin)->post('/admin/products', [
        'title' => 'Too Wordy',
        'description' => 'Test description',
        'in_stock' => true,
        'seo_description' => str_repeat('a', 501),
    ]);

    $response->assertSessionHasErrors('seo_description');
});
