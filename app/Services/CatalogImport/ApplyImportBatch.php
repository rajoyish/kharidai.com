<?php

namespace App\Services\CatalogImport;

use App\Enums\CatalogChangeSource;
use App\Enums\ImportBatchStatus;
use App\Enums\ImportItemDecision;
use App\Enums\ImportItemKind;
use App\Enums\ImportItemStatus;
use App\Enums\ProductType;
use App\Models\CatalogAuditLog;
use App\Models\ImportBatch;
use App\Models\ImportBatchItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SupplierOffer;
use App\Models\TermsPreset;
use App\Models\User;
use App\Services\Procurement\ActiveOfferSelector;
use App\Services\Procurement\SupplierPricingRule;
use App\Services\Procurement\VariantPriceHistory;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Applies the decided items of an import batch to the catalog.
 *
 * - **Changed** and **missing** items update the linked offer's name, credits
 *   and stock. Storefront text is never touched.
 * - **New** items are linked to an existing variant, or become a new variant
 *   or a new hidden product, priced by the supplier's pricing rule (or the
 *   item's override). Purchase-only instructions become an unpublished guide.
 *   Nothing is created from an item sold out at the supplier: it stays
 *   pending until a later scan or upload sees it back in stock.
 *   A new-variant item with no target product is a plan of a product not in
 *   the catalog yet: it joins that product, or creates it if it is first.
 *   Plans of one new product share it: a new-product item whose proposed
 *   title and type match a product this batch created, or one already in
 *   the catalog, becomes another variant of that product. A proposed
 *   variant name the product already has links to that variant instead of
 *   adding a duplicate.
 * - **Skipped** new items are remembered, so later scans stop raising them.
 *
 * Each item applies in its own transaction: one that fails, such as a
 * supplier with no credit price yet, stays pending with its error and leaves
 * the rest alone. The batch is done once no item is pending.
 */
class ApplyImportBatch
{
    /**
     * Product signature => the variant a new-product item of the running batch
     * created, so later items with the same proposed product join it. Built
     * once per run instead of re-reading every applied item for each one.
     *
     * @var array<string, int>|null
     */
    private ?array $variantsBySignature = null;

    public function __construct(
        private readonly ActiveOfferSelector $selector,
        private readonly SupplierPricingRule $pricingRule,
        private readonly VariantPriceHistory $priceHistory,
        private readonly ImportCategoryResolver $categories,
    ) {}

    /**
     * Apply every pending item that has a decision, or only the given items.
     *
     * @param  list<int>|null  $itemIds  Limit the run to these items of the batch.
     * @return array{applied: int, skipped: int, failed: int, undecided: int}
     */
    public function apply(ImportBatch $batch, User $admin, ?array $itemIds = null): array
    {
        $counts = ['applied' => 0, 'skipped' => 0, 'failed' => 0, 'undecided' => 0];

        if (! $batch->isPending()) {
            return $counts;
        }

        $batch->loadMissing('supplier');
        $this->variantsBySignature = null;

        $items = $batch->items()
            ->where('status', ImportItemStatus::Pending)
            ->when($itemIds !== null, fn ($query) => $query->whereKey($itemIds))
            ->orderBy('id')
            ->get();

        foreach ($items as $item) {
            if ($item->decision === null) {
                $counts['undecided']++;

                continue;
            }

            $item->setRelation('batch', $batch);
            $counts[$this->applyItem($item, $admin)]++;
        }

        $this->closeIfDone($batch, $admin);

        return $counts;
    }

    /**
     * Throw the batch away without changing the catalog.
     */
    public function reject(ImportBatch $batch, User $admin): void
    {
        if (! $batch->isPending()) {
            return;
        }

        DB::transaction(function () use ($batch, $admin): void {
            $batch->items()->where('status', ImportItemStatus::Pending)->update(['status' => ImportItemStatus::Skipped]);
            $batch->update(['status' => ImportBatchStatus::Rejected, 'reviewed_by' => $admin->id, 'reviewed_at' => now()]);
        });
    }

    /**
     * @return 'applied'|'skipped'|'failed'
     */
    private function applyItem(ImportBatchItem $item, User $admin): string
    {
        try {
            $variant = DB::transaction(fn (): ?ProductVariant => match ($item->decision) {
                ImportItemDecision::Skip => $this->skip($item),
                ImportItemDecision::Apply => $this->recordChange($item),
                ImportItemDecision::Link => $this->link($item, $this->targetVariant($item), $admin),
                ImportItemDecision::NewVariant => $this->link($item, $this->variantFor($this->assertInStock($item), $item->target_product_id === null ? $this->proposedProduct($item, $admin) : $this->targetProduct($item), $admin), $admin),
                ImportItemDecision::NewProduct => $this->link($item, $this->variantFor($this->assertInStock($item), $this->proposedProduct($item, $admin), $admin), $admin),
                null => throw new RuntimeException('Choose what to do with this item.'),
            });
        } catch (RuntimeException $exception) {
            // The column holds 255 characters; a longer message would fail the save.
            $item->update(['error' => mb_substr($exception->getMessage(), 0, 255)]);

            return 'failed';
        }

        if ($variant !== null && $this->joinsProposedProduct($item)) {
            $this->variantsBySignature[$this->proposedSignature($item)] ??= $variant->id;
        }

        $isSkip = $item->decision === ImportItemDecision::Skip;

        $item->update([
            'status' => $isSkip ? ImportItemStatus::Skipped : ImportItemStatus::Applied,
            'target_variant_id' => $variant->id ?? $item->target_variant_id,
            'error' => null,
        ]);

        if ($variant !== null) {
            $this->selector->reselect($variant, CatalogChangeSource::ImportBatch, $admin);
        }

        return $isSkip ? 'skipped' : 'applied';
    }

    private function skip(ImportBatchItem $item): null
    {
        if ($item->kind === ImportItemKind::New) {
            $this->offerFor($item)->fill(['ignored_at' => now()])->save();
        }

        return null;
    }

    /**
     * A changed or missing item: the linked offer follows the supplier.
     */
    private function recordChange(ImportBatchItem $item): ?ProductVariant
    {
        $offer = SupplierOffer::query()
            ->where('supplier_id', $item->batch->supplier_id)
            ->where('supplier_item_key', $item->supplier_item_key)
            ->first();

        if ($offer === null) {
            throw new RuntimeException('The supplier offer no longer exists.');
        }

        $payload = $item->payload;
        $offer->fill([
            'supplier_item_name' => $payload['name'],
            'cost_credits' => $payload['cost_credits'],
            'in_stock' => (bool) $payload['in_stock'],
        ]);

        if ($offer->isDirty()) {
            $offer->last_changed_at = now();
            $offer->save();
        }

        return ProductVariant::query()->find($offer->product_variant_id);
    }

    private function link(ImportBatchItem $item, ProductVariant $variant, User $admin): ProductVariant
    {
        $offer = $this->offerFor($item);

        $hasOtherOfferFromSupplier = SupplierOffer::query()
            ->where('product_variant_id', $variant->id)
            ->where('supplier_id', $item->batch->supplier_id)
            ->when($offer->exists, fn ($query) => $query->whereKeyNot($offer->id))
            ->exists();

        if ($hasOtherOfferFromSupplier) {
            throw new RuntimeException('That variant already has an offer from this supplier.');
        }

        $offer->fill(['product_variant_id' => $variant->id, 'ignored_at' => null])->save();
        CatalogAuditLog::record($variant, 'offer_linked', CatalogChangeSource::ImportBatch, $admin, null, [
            'supplier_offer_id' => $offer->id,
            'supplier_item_name' => $offer->supplier_item_name,
        ]);

        return $variant;
    }

    private function createProduct(ImportBatchItem $item, User $admin): Product
    {
        $proposed = $item->payload['product'] ?? [];
        $type = ProductType::tryFrom((string) ($proposed['type'] ?? '')) ?? ProductType::Digital;

        $product = Product::create([
            'type' => $type,
            'title' => (string) ($proposed['title'] ?? $item->payload['name']),
            'description' => PlainTextHtml::from($proposed['description'] ?? null),
            'seo_title' => $proposed['seo_title'] ?? null,
            'seo_description' => $proposed['seo_description'] ?? null,
            'is_visible' => false,
            'in_stock' => true,
        ]);

        $categoryIds = [];

        foreach ($proposed['category_slugs'] ?? [] as $slug) {
            $category = $this->categories->findOrCreate($slug, $proposed['new_categories'] ?? []);

            if ($category->type !== null && $category->type !== $type) {
                throw new RuntimeException("Category {$category->slug} is {$category->type->value}, which a {$type->value} product cannot use.");
            }

            $categoryIds[] = $category->id;
        }

        $product->categories()->sync(array_unique($categoryIds));

        CatalogAuditLog::record($product, 'product_created', CatalogChangeSource::ImportBatch, $admin, null, ['title' => $product->title, 'is_visible' => false]);

        return $product;
    }

    /**
     * The product's variant with the proposed name, or a new one. Two plans
     * proposed under one name are the same offering, so a second item never
     * makes a duplicate: it becomes another offer of the variant (or fails
     * with the link's message when the same supplier already sells it).
     */
    private function variantFor(ImportBatchItem $item, Product $product, User $admin): ProductVariant
    {
        $name = mb_strtolower(trim((string) ($item->payload['variant']['name'] ?? $item->payload['name'])));

        return $product->variants()->get()->first(fn (ProductVariant $variant): bool => mb_strtolower(trim($variant->name)) === $name)
            ?? $this->createVariant($item, $product, $admin);
    }

    /**
     * The product a new-product item, or a variant of a product not in the
     * catalog yet (see CatalogConsolidator), belongs to: the one this batch
     * or the catalog already has under the proposed title, or a new one. So
     * whichever item of the product is approved first creates it, and every
     * later one joins it.
     */
    private function proposedProduct(ImportBatchItem $item, User $admin): Product
    {
        return $this->productCreatedByBatchFor($item) ?? $this->existingProductFor($item) ?? $this->createProduct($item, $admin);
    }

    private function joinsProposedProduct(ImportBatchItem $item): bool
    {
        return $item->decision === ImportItemDecision::NewProduct
            || ($item->decision === ImportItemDecision::NewVariant && $item->target_product_id === null);
    }

    /**
     * A catalog product with the proposed title and type, so a new product
     * proposed again later, by another batch or supplier, joins it instead of
     * becoming a second product of the same name. Products retired by
     * `catalog:reset` (hidden, with no supplier offer) are left alone.
     */
    private function existingProductFor(ImportBatchItem $item): ?Product
    {
        $type = ProductType::tryFrom((string) ($item->payload['product']['type'] ?? '')) ?? ProductType::Digital;
        $title = mb_strtolower(trim((string) ($item->payload['product']['title'] ?? $item->payload['name'])));

        return Product::query()
            ->where('type', $type)
            ->whereRaw('LOWER(TRIM(title)) = ?', [$title])
            ->where(fn ($query) => $query->where('is_visible', true)->orWhereHas('variants.supplierOffers'))
            ->orderBy('id')
            ->first();
    }

    /**
     * A variant priced by the supplier's rule, with an unpublished guide when
     * the item carries purchase-only instructions.
     */
    private function createVariant(ImportBatchItem $item, Product $product, User $admin): ProductVariant
    {
        $proposed = $item->payload['variant'] ?? [];
        $supplier = $item->batch->supplier;
        $input = $this->pricingRule->quoteInput($supplier, (string) $item->payload['cost_credits'], $item->pricing_override ?? []);
        $isDigital = $product->type === ProductType::Digital;

        // Like the admin variant form: validity and members-only text are digital-only.
        $name = (string) ($proposed['name'] ?? $item->payload['name']);
        $validityMonths = $isDigital ? ($proposed['validity_months'] ?? null) : null;
        $hiddenDescription = $isDigital ? PlainTextHtml::from($proposed['hidden_description'] ?? null) : null;

        // Terms written into the file win; without them, a preset's rule may supply them.
        $termsPreset = $hiddenDescription === null ? TermsPreset::suggestFor($product, $name, $validityMonths) : null;

        $created = $this->priceHistory->createFromQuote($product, [
            'name' => $name,
            'validity_months' => $validityMonths,
            'details' => $proposed['details'] ?? null,
            'hidden_description' => $hiddenDescription,
            'terms_preset_id' => $termsPreset?->id,
            'in_stock' => (bool) $item->payload['in_stock'],
        ], $input, $admin);

        if ($created === null) {
            throw new RuntimeException("{$supplier->name} has no credit price yet. Add a top-up, or set a manual credit rate for this item.");
        }

        $guide = $item->payload['guide'] ?? null;

        if (is_array($guide) && filled($guide['content'] ?? null) && $product->type->supportsGuides()) {
            $product->guides()->create([
                'title' => (string) ($guide['title'] ?? 'How to use'),
                'content' => PlainTextHtml::from((string) $guide['content']),
                'is_published' => false,
                'sort_order' => $product->guides()->count(),
            ])->syncEmbeddedMedia();
        }

        CatalogAuditLog::record($created['variant'], 'variant_created', CatalogChangeSource::ImportBatch, $admin, null, [
            'name' => $created['variant']->name,
            'price_npr' => $created['variant']->price_npr,
        ]);

        return $created['variant'];
    }

    /**
     * Only an item the supplier has in stock may add a product or a variant.
     */
    private function assertInStock(ImportBatchItem $item): ImportBatchItem
    {
        if (! (bool) ($item->payload['in_stock'] ?? false)) {
            throw new RuntimeException('Sold out at the supplier. It can be added once a scan or upload shows it back in stock.');
        }

        return $item;
    }

    /**
     * The product an earlier new-product item of this batch created for the
     * same proposed title and type, if it still exists.
     */
    private function productCreatedByBatchFor(ImportBatchItem $item): ?Product
    {
        if ($this->variantsBySignature === null) {
            $this->variantsBySignature = [];

            $item->batch->items()
                ->where('status', ImportItemStatus::Applied)
                ->where(fn ($query) => $query->where('decision', ImportItemDecision::NewProduct)
                    ->orWhere(fn ($query) => $query->where('decision', ImportItemDecision::NewVariant)->whereNull('target_product_id')))
                ->whereNotNull('target_variant_id')
                ->orderBy('id')
                ->get(['id', 'payload', 'target_variant_id'])
                ->each(function (ImportBatchItem $sibling): void {
                    $this->variantsBySignature[$this->proposedSignature($sibling)] ??= (int) $sibling->target_variant_id;
                });
        }

        $signature = $this->proposedSignature($item);
        $variantId = $this->variantsBySignature[$signature] ?? null;
        $product = $variantId === null ? null : ProductVariant::query()->with('product')->find($variantId)?->product;

        // Deleted since: let the product this item creates take its place.
        if ($product === null) {
            unset($this->variantsBySignature[$signature]);
        }

        return $product;
    }

    private function proposedSignature(ImportBatchItem $item): string
    {
        return $this->productSignature($item->payload['product']['title'] ?? $item->payload['name'], $item->payload['product']['type'] ?? null);
    }

    private function productSignature(mixed $title, mixed $type): string
    {
        $type = ProductType::tryFrom((string) $type) ?? ProductType::Digital;

        return $type->value.'|'.mb_strtolower(trim((string) $title));
    }

    private function targetVariant(ImportBatchItem $item): ProductVariant
    {
        return ProductVariant::query()->find($item->target_variant_id)
            ?? throw new RuntimeException('Choose the variant to link this item to.');
    }

    private function targetProduct(ImportBatchItem $item): Product
    {
        return Product::query()->find($item->target_product_id)
            ?? throw new RuntimeException('Choose the product to add this variant to.');
    }

    /**
     * The supplier's offer for this item, built unlinked if it is new.
     */
    private function offerFor(ImportBatchItem $item): SupplierOffer
    {
        return SupplierOffer::query()->firstOrNew(
            ['supplier_id' => $item->batch->supplier_id, 'supplier_item_key' => $item->supplier_item_key],
            [
                'supplier_item_name' => $item->payload['name'],
                'cost_credits' => $item->payload['cost_credits'],
                'in_stock' => (bool) $item->payload['in_stock'],
                'last_seen_at' => now(),
                'last_changed_at' => now(),
            ],
        );
    }

    private function closeIfDone(ImportBatch $batch, User $admin): void
    {
        if ($batch->items()->where('status', ImportItemStatus::Pending)->exists()) {
            return;
        }

        $batch->update(['status' => ImportBatchStatus::Applied, 'reviewed_by' => $admin->id, 'reviewed_at' => now()]);
    }
}
