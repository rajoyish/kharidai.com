<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AdvanceType;
use App\Enums\PricingStrategy;
use App\Enums\ProductType;
use App\Http\Controllers\Concerns\FlashesToasts;
use App\Http\Controllers\Concerns\StoresSeoFriendlyImages;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ProductController extends Controller
{
    use FlashesToasts;
    use StoresSeoFriendlyImages;

    /**
     * The session key holding the admin's last chosen product type filter.
     */
    private const string TYPE_FILTER_SESSION_KEY = 'admin.products.type';

    /**
     * How many products the admin list shows per page.
     */
    private const int PRODUCTS_PER_PAGE = 25;

    /**
     * How many months, the current one included, the "products added" chart covers.
     */
    private const int ADDED_BY_MONTH_SPAN = 8;

    public function index(Request $request): Response|RedirectResponse
    {
        if ($request->query->has('type')) {
            $type = ProductType::tryFrom((string) $request->query('type'));

            $type
                ? $request->session()->put(self::TYPE_FILTER_SESSION_KEY, $type->value)
                : $request->session()->forget(self::TYPE_FILTER_SESSION_KEY);
        } elseif ($request->query->count() === 0 && $request->session()->has(self::TYPE_FILTER_SESSION_KEY)) {
            return to_route('admin.products.index', [
                'type' => $request->session()->get(self::TYPE_FILTER_SESSION_KEY),
            ]);
        } else {
            $type = null;
        }

        $search = $request->string('search')->trim()->value();

        $products = Product::query()
            ->with(['categories:id,name', 'variants:id,product_id,name,in_stock'])
            ->when($type, fn ($query) => $query->where('type', $type))
            ->when($search, fn ($query) => $query->where('title', 'like', "%{$search}%"))
            ->latest()
            ->paginate(self::PRODUCTS_PER_PAGE)
            ->withQueryString();

        return Inertia::render('Admin/Products/Index', [
            'products' => $products,
            'stats' => $this->productStats($type),
            'productTypes' => $this->productTypeOptions(),
            'filters' => ['type' => $type?->value, 'search' => $search],
            'mergeTargets' => Inertia::optional(fn () => Product::query()
                ->where('type', '!=', ProductType::Service)
                ->orderBy('title')
                ->get(['id', 'title', 'type'])
                ->map(fn (Product $product): array => ['id' => $product->id, 'label' => $product->title, 'type' => $product->type->value])),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Admin/Products/Create', [
            'categories' => $this->categoryOptions(),
            'productTypes' => $this->productTypeOptions(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate(
            array_merge($this->productValidationRules(), $this->serviceValidationRules($request)),
            $this->productValidationMessages(),
        );

        $validated = $this->discardHiddenDescriptionForNonDigital($validated);

        $uploadedFiles = [];

        try {
            if ($request->hasFile('image')) {
                $imagePath = $this->storeImageWithSeoName($request->file('image'), 'products', $validated['title']);

                if ($imagePath === false) {
                    abort(500, 'Failed to store the product image.');
                }

                $validated['image'] = $imagePath;
                $uploadedFiles[] = $imagePath;
            }

            $galleryPaths = $this->storeNewGalleryFiles($request, $uploadedFiles, $validated['title']);

            $product = DB::transaction(function () use ($validated, $request, $galleryPaths): Product {
                $product = Product::create($validated);
                $product->categories()->sync($request->input('category_ids', []));
                $this->syncGalleries($request, $product, $galleryPaths);
                $this->syncServiceDetail($request, $product);

                return $product;
            });
        } catch (\Throwable $e) {
            if (! empty($uploadedFiles)) {
                Storage::disk('public')->delete($uploadedFiles);
            }
            throw $e;
        }

        $this->toast('success', 'Product created successfully.', action: $this->storefrontAction($product));

        return redirect()->route('admin.products.index');
    }

    public function edit(Product $product): Response
    {
        $product->load('galleries', 'categories:id', 'serviceDetail');

        // Hidden by default on the model so it never leaks to guests; the
        // admin form needs it back to populate the editor.
        $product->makeVisible('hidden_description');

        return Inertia::render('Admin/Products/Edit', [
            'product' => $product,
            'categories' => $this->categoryOptions(),
            'productTypes' => $this->productTypeOptions(),
        ]);
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        $validated = $request->validate(
            array_merge($this->productValidationRules(), $this->serviceValidationRules($request)),
            $this->productValidationMessages(),
        );

        $validated = $this->discardHiddenDescriptionForNonDigital($validated);

        unset($validated['image']);
        $oldImage = null;
        $uploadedFiles = [];

        try {
            if ($request->hasFile('image')) {
                if ($product->image) {
                    $oldImage = $product->image;
                }
                $imagePath = $this->storeImageWithSeoName($request->file('image'), 'products', $validated['title'] ?? $product->title);

                if ($imagePath === false) {
                    abort(500, 'Failed to store the product image.');
                }

                $validated['image'] = $imagePath;
                $uploadedFiles[] = $imagePath;
            }

            $galleryPaths = $this->storeNewGalleryFiles($request, $uploadedFiles, $validated['title'] ?? $product->title);

            DB::transaction(function () use ($validated, $request, $product, $galleryPaths) {
                $product->update($validated);
                $product->categories()->sync($request->input('category_ids', []));
                $this->syncGalleries($request, $product, $galleryPaths);
                $this->syncServiceDetail($request, $product);
            });

            if ($oldImage) {
                Storage::disk('public')->delete($oldImage);
            }
        } catch (\Throwable $e) {
            if (! empty($uploadedFiles)) {
                Storage::disk('public')->delete($uploadedFiles);
            }
            throw $e;
        }

        $this->toast('success', 'Product updated successfully.', action: $this->storefrontAction($product));

        return redirect()->route('admin.products.index');
    }

    public function destroy(Product $product): RedirectResponse
    {
        if (! $this->deleteProductUnlessOrdered($product)) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'This product is part of an order. Hide it to remove it from the storefront.']);

            return to_route('admin.products.index');
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Product deleted successfully.']);

        return to_route('admin.products.index');
    }

    /**
     * Apply one action to every selected product. Each product is saved or
     * deleted on its own so model events (storefront cache, audit log) still
     * fire; a delete skips products that are part of an order.
     */
    public function batch(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['show', 'hide', 'in_stock', 'out_of_stock', 'delete'])],
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer', 'distinct'],
        ]);

        $products = Product::query()->whereKey($validated['ids'])->get();

        if ($validated['action'] === 'delete') {
            $deleted = $products->filter(fn (Product $product): bool => $this->deleteProductUnlessOrdered($product))->count();
            $skipped = $products->count() - $deleted;

            Inertia::flash('toast', [
                'type' => $skipped > 0 ? 'warning' : 'success',
                'message' => trim(sprintf(
                    'Deleted %d %s. %s',
                    $deleted,
                    Str::plural('product', $deleted),
                    $skipped > 0 ? sprintf('%d %s part of an order, so hide %s instead.', $skipped, $skipped === 1 ? 'is' : 'are', $skipped === 1 ? 'it' : 'them') : '',
                )),
            ]);

            return back();
        }

        [$attribute, $value, $outcome] = match ($validated['action']) {
            'show' => ['is_visible', true, 'shown on the storefront'],
            'hide' => ['is_visible', false, 'hidden from the storefront'],
            'in_stock' => ['in_stock', true, 'marked in stock'],
            'out_of_stock' => ['in_stock', false, 'marked out of stock'],
        };

        DB::transaction(fn () => $products->each(fn (Product $product) => $product->update([$attribute => $value])));

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => sprintf('%d %s %s.', $products->count(), Str::plural('product', $products->count()), $outcome),
        ]);

        return back();
    }

    /**
     * Delete a product and its images. Returns false, leaving it in place, when
     * one of its variants is part of an order.
     */
    protected function deleteProductUnlessOrdered(Product $product): bool
    {
        $images = $product->galleries()->pluck('image_path');
        if ($product->image) {
            $images->push($product->image);
        }

        try {
            $product->deleteOrFail();
        } catch (QueryException $exception) {
            if ($exception->getCode() !== '23000' || ! OrderItem::whereIn('product_variant_id', $product->variants()->select('id'))->exists()) {
                throw $exception;
            }

            return false;
        }

        Storage::disk('public')->delete($images->all());

        return true;
    }

    public function toggleStock(Product $product): RedirectResponse
    {
        $product->update([
            'in_stock' => ! $product->in_stock,
        ]);

        $status = $product->in_stock ? 'listed in stock' : 'unlisted as out of stock';

        return redirect()->back()->with('success', "Product is now {$status}.");
    }

    public function toggleVisibility(Product $product): RedirectResponse
    {
        $product->update([
            'is_visible' => ! $product->is_visible,
        ]);

        $status = $product->is_visible ? 'visible on the storefront' : 'hidden from the storefront';

        return redirect()->back()->with('success', "Product is now {$status}.");
    }

    /**
     * Catalog health figures for the selected product type (every type when
     * none is chosen), counted in one query. "Listed" matches
     * {@see Product::whereListable()}; "out of stock" covers products switched
     * off by hand and those whose every variant has run out.
     *
     * @return array{total: int, listed: int, out_of_stock: int, hidden: int, uncategorized: int, variants: int, added_by_month: list<array{month: string, label: string, count: int}>}
     */
    protected function productStats(?ProductType $type): array
    {
        $counts = Product::query()
            ->when($type, fn ($query) => $query->where('type', $type))
            ->toBase()
            ->selectRaw('count(*) as total')
            ->selectRaw('coalesce(sum(case when is_visible = 1 and in_stock = 1 and has_variant_in_stock = 1 then 1 else 0 end), 0) as listed')
            ->selectRaw('coalesce(sum(case when in_stock = 0 or has_variant_in_stock = 0 then 1 else 0 end), 0) as out_of_stock')
            ->selectRaw('coalesce(sum(case when is_visible = 0 then 1 else 0 end), 0) as hidden')
            ->selectRaw('coalesce(sum(case when not exists (select 1 from category_product where category_product.product_id = products.id) then 1 else 0 end), 0) as uncategorized')
            ->first();

        $variants = ProductVariant::query()
            ->when($type, fn ($query) => $query->whereHas('product', fn ($query) => $query->where('type', $type)))
            ->count();

        return [
            'total' => (int) $counts->total,
            'listed' => (int) $counts->listed,
            'out_of_stock' => (int) $counts->out_of_stock,
            'hidden' => (int) $counts->hidden,
            'uncategorized' => (int) $counts->uncategorized,
            'variants' => $variants,
            'added_by_month' => $this->productsAddedByMonth($type),
        ];
    }

    /**
     * How many products were added in each of the last
     * {@see self::ADDED_BY_MONTH_SPAN} months, oldest first and ending with the
     * current month; months with no new products are included as zero. Grouped
     * in PHP so the query stays portable between MySQL and SQLite.
     *
     * @return list<array{month: string, label: string, count: int}>
     */
    protected function productsAddedByMonth(?ProductType $type): array
    {
        $firstMonth = now()->startOfMonth()->subMonths(self::ADDED_BY_MONTH_SPAN - 1);

        $countsByMonth = Product::query()
            ->when($type, fn ($query) => $query->where('type', $type))
            ->where('created_at', '>=', $firstMonth)
            ->pluck('created_at')
            ->countBy(fn ($createdAt): string => $createdAt->format('Y-m'));

        return collect(range(0, self::ADDED_BY_MONTH_SPAN - 1))
            ->map(function (int $offset) use ($firstMonth, $countsByMonth): array {
                $month = $firstMonth->copy()->addMonths($offset);

                return [
                    'month' => $month->format('Y-m'),
                    'label' => $month->format('M Y'),
                    'count' => $countsByMonth->get($month->format('Y-m'), 0),
                ];
            })
            ->all();
    }

    /**
     * The selectable categories for admin forms, carrying their `type` so the
     * form can filter the options to match the chosen product type.
     *
     * @return Collection<int, Category>
     */
    protected function categoryOptions()
    {
        return Category::orderBy('name')->get(['id', 'parent_id', 'name', 'type']);
    }

    /**
     * The selectable product types for admin forms.
     *
     * @return list<array{value: string, label: string}>
     */
    protected function productTypeOptions(): array
    {
        return array_map(
            fn (ProductType $type): array => ['value' => $type->value, 'label' => $type->label()],
            ProductType::cases(),
        );
    }

    /**
     * The members-only hidden description exists only for digital products; the
     * admin form doesn't render the field for other types, so wipe any stale
     * value when a product is saved as (or converted to) a non-digital type.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function discardHiddenDescriptionForNonDigital(array $validated): array
    {
        if (($validated['type'] ?? null) !== ProductType::Digital->value) {
            $validated['hidden_description'] = null;
        }

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    protected function productValidationRules(): array
    {
        return [
            'type' => ['nullable', Rule::enum(ProductType::class)],
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'hidden_description' => 'nullable|string',
            'image' => 'nullable|image|max:2048',
            'image_alt' => 'nullable|string|max:255',
            'seo_title' => 'nullable|string|max:255',
            'seo_description' => 'nullable|string|max:500',
            'in_stock' => 'boolean',
            'is_visible' => 'boolean',
            'category_ids' => 'nullable|array',
            'category_ids.*' => 'integer|exists:categories,id',
            'update_galleries' => 'nullable|boolean',
            'new_galleries' => 'nullable|array|max:6',
            'new_galleries.*' => 'image|max:1024',
            'existing_galleries' => 'nullable|array',
            'existing_galleries.*' => 'integer|exists:galleries,id',
            'gallery_orders' => 'nullable|array|max:6',
            'gallery_orders.*' => 'string|distinct',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function productValidationMessages(): array
    {
        return [
            'gallery_orders.max' => 'A product can have a maximum of 6 gallery images.',
            'new_galleries.*.max' => 'Each new image must be strictly under 1 MB.',
        ];
    }

    /**
     * Validation rules for the service configuration, only enforced when the
     * product being saved is a service. The `pricing_config` payload is validated
     * against the selected strategy's own rules so nothing is hardcoded here.
     *
     * @return array<string, mixed>
     */
    protected function serviceValidationRules(Request $request): array
    {
        if ($request->input('type') !== ProductType::Service->value) {
            return [];
        }

        $rules = [
            'pricing_strategy' => ['required', Rule::enum(PricingStrategy::class)],
            'pricing_config' => ['nullable', 'array'],
            'requires_brief' => ['boolean'],
            'delivery_days' => ['nullable', 'integer', 'min:0'],
            'revisions' => ['nullable', 'integer', 'min:0'],
            'requires_contract' => ['boolean'],
            'requires_advance' => ['boolean'],
            'advance_type' => [Rule::requiredIf($request->boolean('requires_advance')), 'nullable', Rule::enum(AdvanceType::class)],
            'advance_value' => [Rule::requiredIf($request->boolean('requires_advance')), 'nullable', 'integer', 'min:0'],
        ];

        $strategy = PricingStrategy::tryFrom((string) $request->input('pricing_strategy'));

        if ($strategy !== null) {
            foreach ($strategy->calculator()->configRules() as $key => $rule) {
                $rules["pricing_config.{$key}"] = $rule;
            }
        }

        return $rules;
    }

    /**
     * Create or update the service detail for a service product, and remove it
     * when a product is no longer a service.
     */
    protected function syncServiceDetail(Request $request, Product $product): void
    {
        if ($product->type !== ProductType::Service) {
            $product->serviceDetail()->delete();

            return;
        }

        $product->serviceDetail()->updateOrCreate([], [
            'requires_brief' => $request->boolean('requires_brief', true),
            'delivery_days' => $request->input('delivery_days'),
            'revisions' => $request->input('revisions'),
            'pricing_strategy' => $request->input('pricing_strategy'),
            'pricing_config' => $request->input('pricing_config'),
            'requires_contract' => $request->boolean('requires_contract'),
            'requires_advance' => $request->boolean('requires_advance'),
            'advance_type' => $request->boolean('requires_advance') ? $request->input('advance_type') : null,
            'advance_value' => $request->boolean('requires_advance') ? $request->input('advance_value') : null,
        ]);

        $product->ensureOrderableVariant();
    }

    /**
     * Persist newly uploaded gallery files to disk before the database
     * transaction so no I/O is performed while a transaction is open.
     *
     * @param  list<string>  $uploadedFiles  tracked for rollback cleanup on failure
     * @param  string|null  $titlePrefix  the product title, to lead each filename with
     * @return array<int, string> map of the new_galleries request index to its stored path
     */
    protected function storeNewGalleryFiles(Request $request, array &$uploadedFiles, ?string $titlePrefix = null): array
    {
        if (! $request->boolean('update_galleries')) {
            return [];
        }

        $newFiles = $request->file('new_galleries', []);
        $storedPaths = [];

        // Only store files actually referenced by the submitted order.
        foreach ($request->input('gallery_orders', []) as $orderItem) {
            if (! Str::startsWith($orderItem, 'new:')) {
                continue;
            }

            $index = (int) substr($orderItem, 4);
            $file = $newFiles[$index] ?? null;

            if (! $file instanceof UploadedFile || isset($storedPaths[$index])) {
                continue;
            }

            $path = $this->storeImageWithSeoName($file, 'products/gallery', $titlePrefix);

            if ($path === false) {
                continue;
            }

            $uploadedFiles[] = $path;
            $storedPaths[$index] = $path;
        }

        return $storedPaths;
    }

    /**
     * Reconcile the product's gallery records with the submitted order using
     * files already stored by {@see storeNewGalleryFiles()}. DB writes only.
     *
     * @param  array<int, string>  $storedPaths  map of new_galleries index to its stored path
     */
    protected function syncGalleries(Request $request, Product $product, array $storedPaths): void
    {
        if (! $request->boolean('update_galleries')) {
            return;
        }

        $existingKept = $request->input('existing_galleries', []);
        $orders = $request->input('gallery_orders', []);

        $toDelete = [];

        // Delete removed existing galleries
        $product->galleries()->whereNotIn('id', $existingKept)->get()->each(function ($gallery) use (&$toDelete) {
            $toDelete[] = $gallery->image_path;
            $gallery->delete();
        });

        // Update and insert based on order
        $sortOrder = 0;
        foreach ($orders as $orderItem) {
            if (Str::startsWith($orderItem, 'existing:')) {
                $id = (int) substr($orderItem, 9);
                if (in_array($id, $existingKept)) {
                    $product->galleries()->where('id', $id)->update(['sort_order' => $sortOrder]);
                    $sortOrder++;
                }
            } elseif (Str::startsWith($orderItem, 'new:')) {
                $index = (int) substr($orderItem, 4);
                if (isset($storedPaths[$index])) {
                    $product->galleries()->create([
                        'image_path' => $storedPaths[$index],
                        'sort_order' => $sortOrder,
                    ]);
                    $sortOrder++;
                }
            }
        }

        if (! empty($toDelete)) {
            DB::afterCommit(function () use ($toDelete) {
                Storage::disk('public')->delete($toDelete);
            });
        }
    }
}
