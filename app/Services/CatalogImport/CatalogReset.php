<?php

namespace App\Services\CatalogImport;

use App\Enums\ImportBatchStatus;
use App\Enums\ImportItemStatus;
use App\Models\CatalogEnrichment;
use App\Models\Category;
use App\Models\Gallery;
use App\Models\ImportBatch;
use App\Models\ImportBatchItem;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SupplierOffer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Empties the catalog so it can be rebuilt from the supplier bots through
 * AI enrichment and review (see `catalog:reset`).
 *
 * Every product, variant and category goes, with what hangs off them: guides,
 * galleries and their images, price history, cart lines and category links.
 * Supplier offers stay, unlinked, so the next export or scan raises every
 * in-stock item as new. Batches waiting for review and AI runs describe the
 * old catalog, so they are rejected and deleted.
 *
 * Past orders read what was bought through the variant, so a variant that
 * is part of an order is kept, with its product, hidden and out of stock and
 * with no supplier offer: a "retired" product, which enrichment and approval
 * leave alone.
 */
class CatalogReset
{
    /**
     * What a reset would remove and keep.
     *
     * @return array{products: int, variants: int, categories: int, kept_products: int, kept_variants: int, linked_offers: int, pending_batches: int}
     */
    public function preview(): array
    {
        $orderedVariantIds = $this->orderedVariantIds();
        $keptProductIds = $this->keptProductIds($orderedVariantIds);

        return [
            'products' => Product::query()->whereKeyNot($keptProductIds)->count(),
            'variants' => ProductVariant::query()->whereKeyNot($orderedVariantIds)->count(),
            'categories' => Category::query()->count(),
            'kept_products' => count($keptProductIds),
            'kept_variants' => count($orderedVariantIds),
            'linked_offers' => SupplierOffer::query()->whereNotNull('product_variant_id')->count(),
            'pending_batches' => ImportBatch::query()->where('status', ImportBatchStatus::Pending)->count(),
        ];
    }

    /**
     * @return array{products: int, variants: int, categories: int, kept_products: int, kept_variants: int, linked_offers: int, pending_batches: int}
     */
    public function reset(): array
    {
        $counts = $this->preview();

        $images = DB::transaction(function (): array {
            $orderedVariantIds = $this->orderedVariantIds();
            $keptProductIds = $this->keptProductIds($orderedVariantIds);
            $doomedProducts = Product::query()->whereKeyNot($keptProductIds);

            $images = [
                ...(clone $doomedProducts)->whereNotNull('image')->pluck('image')->all(),
                ...Gallery::query()->whereIn('product_id', (clone $doomedProducts)->select('id'))->pluck('image_path')->all(),
            ];

            SupplierOffer::query()->whereNotNull('product_variant_id')->update(['product_variant_id' => null]);

            ImportBatchItem::query()
                ->where('status', ImportItemStatus::Pending)
                ->whereHas('batch', fn ($query) => $query->where('status', ImportBatchStatus::Pending))
                ->update(['status' => ImportItemStatus::Skipped]);
            ImportBatch::query()->where('status', ImportBatchStatus::Pending)->update(['status' => ImportBatchStatus::Rejected, 'reviewed_at' => now()]);
            CatalogEnrichment::query()->delete();

            // Variants first: the products' cascade would reach ordered ones too.
            ProductVariant::query()->whereKeyNot($orderedVariantIds)->delete();
            $doomedProducts->delete();
            ProductVariant::query()->whereKey($orderedVariantIds)->update(['in_stock' => false]);
            Product::query()->whereKey($keptProductIds)->update(['is_visible' => false, 'in_stock' => false]);
            Category::query()->delete();

            return $images;
        });

        Storage::disk('public')->delete(array_values(array_filter($images)));
        Category::flushStorefrontNavigationCache();

        return $counts;
    }

    /**
     * @return array<int, int>
     */
    private function orderedVariantIds(): array
    {
        return OrderItem::query()->distinct()->pluck('product_variant_id')->map(fn (mixed $id): int => (int) $id)->values()->all();
    }

    /**
     * @param  array<int, int>  $orderedVariantIds
     * @return array<int, int>
     */
    private function keptProductIds(array $orderedVariantIds): array
    {
        return ProductVariant::query()->whereKey($orderedVariantIds)->distinct()->pluck('product_id')->map(fn (mixed $id): int => (int) $id)->values()->all();
    }
}
