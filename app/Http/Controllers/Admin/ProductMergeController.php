<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ProductType;
use App\Http\Controllers\Controller;
use App\Models\ImportBatchItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Folds a duplicate product into another product of the same type: the
 * duplicate's variants move across under the names the admin gives them, and
 * the emptied duplicate is deleted.
 *
 * Variants are moved rather than copied, so the orders, carts, supplier offers
 * and price history that point at them follow along untouched.
 */
class ProductMergeController extends Controller
{
    public function __invoke(Request $request, Product $product): RedirectResponse
    {
        if ($product->type === ProductType::Service) {
            throw ValidationException::withMessages([
                'target_product_id' => 'A service cannot be merged into another product.',
            ]);
        }

        $sourceVariants = $product->variants()->get();

        if ($sourceVariants->isEmpty()) {
            throw ValidationException::withMessages([
                'target_product_id' => 'This product has no variants to move.',
            ]);
        }

        $validated = $request->validate([
            'target_product_id' => [
                'required',
                'integer',
                Rule::notIn([$product->id]),
                Rule::exists('products', 'id')->where('type', $product->type->value),
            ],
            'variants' => ['required', 'array', 'size:'.$sourceVariants->count()],
            'variants.*.id' => ['required', 'integer', 'distinct', Rule::in($sourceVariants->modelKeys())],
            'variants.*.name' => ['required', 'string', 'max:255'],
        ], [
            'target_product_id.required' => 'Choose the product to move the variants into.',
            'target_product_id.not_in' => 'Choose a different product than the duplicate itself.',
            'target_product_id.exists' => 'Choose another '.Str::lower($product->type->label()).' product.',
            'variants.size' => 'Name every variant of this product.',
        ]);

        $target = Product::query()->with('variants:id,product_id,name,in_stock')->findOrFail($validated['target_product_id']);

        $this->ensureNamesAreFree($validated['variants'], $target);

        $images = $product->galleries()->pluck('image_path');

        if ($product->image) {
            $images->push($product->image);
        }

        DB::transaction(function () use ($product, $target, $sourceVariants, $validated): void {
            $names = collect($validated['variants'])->pluck('name', 'id');

            $sourceVariants->each(function (ProductVariant $variant) use ($product, $target, $names): void {
                $variant->product_id = $target->id;
                $variant->name = Str::squish((string) $names[$variant->id]);

                // A variant without its own members-only text shows its
                // product's, so keep what the duplicate showed its buyers.
                if (blank($variant->hidden_description) && filled($product->hidden_description)) {
                    $variant->hidden_description = $product->hidden_description;
                }

                $variant->save();
            });

            ImportBatchItem::query()
                ->where('target_product_id', $product->id)
                ->update(['target_product_id' => $target->id]);

            $product->delete();
            $target->refreshVariantStock();
        });

        Storage::disk('public')->delete($images->all());

        $count = $sourceVariants->count();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => sprintf('Moved %d %s into "%s" and deleted "%s".', $count, Str::plural('variant', $count), $target->title, $product->title),
        ]);

        return to_route('admin.products.index');
    }

    /**
     * Refuse a name the target product already uses, or one given twice, and
     * say whether the clashing variant is still on sale so the admin knows the
     * duplicate may simply be deleted instead.
     *
     * @param  list<array{id: int, name: string}>  $variants
     */
    protected function ensureNamesAreFree(array $variants, Product $target): void
    {
        $normalize = fn (string $name): string => Str::lower(Str::squish($name));

        /** @var Collection<string, ProductVariant> $existing */
        $existing = $target->variants->keyBy(fn (ProductVariant $variant): string => $normalize($variant->name));
        $seen = [];
        $errors = [];

        foreach (array_values($variants) as $index => $variant) {
            $key = $normalize($variant['name']);
            $clash = $existing->get($key);

            if ($clash !== null) {
                $errors["variants.{$index}.name"] = $clash->in_stock
                    ? "\"{$target->title}\" already sells a \"{$clash->name}\" variant, and it is in stock. Delete this duplicate instead, or use another name."
                    : "\"{$target->title}\" already has a \"{$clash->name}\" variant, marked out of stock. Edit that variant instead, or use another name.";
            } elseif (isset($seen[$key])) {
                $errors["variants.{$index}.name"] = 'Give each variant a different name.';
            }

            $seen[$key] = true;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
