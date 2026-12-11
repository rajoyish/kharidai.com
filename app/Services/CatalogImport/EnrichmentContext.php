<?php

namespace App\Services\CatalogImport;

use App\Enums\ImportBatchStatus;
use App\Enums\ImportItemKind;
use App\Enums\ImportItemStatus;
use App\Models\Category;
use App\Models\ImportBatchItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\SupplierOffer;
use App\Models\TermsPreset;
use Illuminate\Support\Collection;

/**
 * The live catalog the AI reads before writing a field: the same five reads
 * the `enrich-supplier-export` skill's step 1 runs against a local copy of
 * production, here run against the real one, plus the new products already
 * proposed in batches waiting for review, so a product proposed for one
 * supplier keeps one title for every other.
 *
 * Products `catalog:reset` retired (hidden, with no supplier offer) are left
 * out: nothing new should be linked to them.
 *
 * Catalog text is typed by people and supplier names come from bots, so the
 * prompt tells the model to treat all of it as data.
 */
class EnrichmentContext
{
    /**
     * How many recent products show the house style.
     */
    private const HOUSE_STYLE_PRODUCTS = 6;

    /**
     * Product descriptions are cut to this many characters: the model needs
     * the tone and the first paragraph, not whole pages.
     */
    private const DESCRIPTION_EXCERPT = 600;

    /**
     * The most proposed products listed; enough for any realistic backlog.
     */
    private const PENDING_PROPOSALS = 150;

    /**
     * @return array{supplier_offers: array<int, array<string, mixed>>, catalog: array<int, array<string, mixed>>, pending_proposals: array<int, array<string, mixed>>, categories: array<int, array<string, mixed>>, terms_presets: array<int, array<string, mixed>>, house_style: array<int, array<string, mixed>>}
     */
    public function build(Supplier $supplier): array
    {
        return [
            'supplier_offers' => $this->offers($supplier),
            'catalog' => $this->catalog(),
            'pending_proposals' => $this->pendingProposals(),
            'categories' => $this->categories(),
            'terms_presets' => $this->termsPresets(),
            'house_style' => $this->houseStyle(),
        ];
    }

    public function json(Supplier $supplier): string
    {
        return json_encode($this->build($supplier), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * The supplier's offers the model has a rule for: linked to a variant,
     * or ignored. An unlinked offer is an item waiting for review, so it is
     * already in the request as an item; listing every one again in the
     * instructions, which every request re-sends, once made a large backlog
     * cost several times what its items did.
     *
     * @return array<int, array<string, mixed>>
     */
    private function offers(Supplier $supplier): array
    {
        return SupplierOffer::query()
            ->where('supplier_id', $supplier->id)
            ->where(fn ($query) => $query->whereNotNull('product_variant_id')->orWhereNotNull('ignored_at'))
            ->with('variant.product:id,title')
            ->orderBy('id')
            ->get()
            ->map(fn (SupplierOffer $offer): array => [
                'key' => $offer->supplier_item_key,
                'name' => $offer->supplier_item_name,
                'in_stock' => (bool) $offer->in_stock,
                'ignored' => $offer->ignored_at !== null,
                'variant_id' => $offer->product_variant_id,
                'variant' => $offer->variant?->name,
                'product' => $offer->variant?->product->title,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function catalog(): array
    {
        return Product::query()
            ->where(fn ($query) => $query->where('is_visible', true)->orWhereHas('variants.supplierOffers'))
            ->with(['variants', 'categories:id,slug'])
            ->withCount('guides')
            ->orderBy('title')
            ->get()
            ->map(fn (Product $product): array => [
                'product_id' => $product->id,
                'title' => $product->title,
                'type' => $product->type->value,
                'is_visible' => (bool) $product->is_visible,
                'description' => $this->excerpt($product->description),
                'product_has_members_details' => filled($this->plain($product->hidden_description)),
                'guides' => (int) $product->getAttribute('guides_count'),
                'categories' => $product->categories->pluck('slug')->values()->all(),
                'variants' => $product->variants->sortBy('name')->map(fn (ProductVariant $variant): array => [
                    'variant_id' => $variant->id,
                    'name' => $variant->name,
                    'validity_months' => $variant->validity_months,
                    'details' => $variant->details,
                    'terms_preset_id' => $variant->terms_preset_id,
                    'has_own_terms' => filled($variant->hidden_description) && $variant->terms_preset_id === null,
                ])->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * New products the AI proposed for items still waiting for review, any
     * supplier, once per title with the variant names proposed under it.
     *
     * @return array<int, array<string, mixed>>
     */
    private function pendingProposals(): array
    {
        return ImportBatchItem::query()
            ->where('kind', ImportItemKind::New)
            ->where('status', ImportItemStatus::Pending)
            ->whereHas('batch', fn ($query) => $query->where('status', ImportBatchStatus::Pending))
            ->orderBy('id')
            ->get(['id', 'payload'])
            ->filter(fn (ImportBatchItem $item): bool => ($item->payload['ai']['decision'] ?? null) === 'new_product' && filled($item->payload['product']['title'] ?? null))
            ->groupBy(fn (ImportBatchItem $item): string => mb_strtolower(trim((string) $item->payload['product']['title'])))
            ->take(self::PENDING_PROPOSALS)
            ->map(fn (Collection $items): array => [
                'title' => $items->first()->payload['product']['title'],
                'type' => $items->first()->payload['product']['type'] ?? 'digital',
                'description' => $items->first()->payload['product']['description'] ?? null,
                'category_slugs' => $items->first()->payload['product']['category_slugs'] ?? [],
                // Categories the proposal declares, created when it is approved.
                'new_categories' => $items->first()->payload['product']['new_categories'] ?? [],
                'variant_names' => $items->pluck('payload.variant.name')->filter()->unique()->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function categories(): array
    {
        return Category::query()
            ->withCount('products')
            ->orderBy('slug')
            ->get()
            ->map(fn (Category $category): array => [
                'slug' => $category->slug,
                'name' => $category->name,
                'type' => $category->type?->value,
                'products' => (int) $category->getAttribute('products_count'),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function termsPresets(): array
    {
        return TermsPreset::query()
            ->orderBy('id')
            ->get()
            ->map(fn (TermsPreset $preset): array => [
                'id' => $preset->id,
                'name' => $preset->name,
                'body' => $this->plain($preset->body),
                'match_validity_months' => $preset->match_validity_months,
                'match_name_contains' => $preset->match_name_contains,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function houseStyle(): array
    {
        return Product::query()
            ->where('type', 'digital')
            ->latest('id')
            ->limit(self::HOUSE_STYLE_PRODUCTS)
            ->get(['title', 'description', 'seo_title', 'seo_description'])
            ->map(fn (Product $product): array => [
                'title' => $product->title,
                'description' => $this->excerpt($product->description),
                'seo_title' => $product->seo_title,
                'seo_description' => $product->seo_description,
            ])
            ->values()
            ->all();
    }

    private function excerpt(?string $html): ?string
    {
        $text = $this->plain($html);

        return $text === null ? null : mb_strimwidth($text, 0, self::DESCRIPTION_EXCERPT, '…');
    }

    /**
     * The rich editor's HTML as plain text, one paragraph per line.
     */
    private function plain(?string $html): ?string
    {
        if (blank($html)) {
            return null;
        }

        $text = preg_replace(['/<br\s*\/?>/i', '/<\/(p|li|h[1-6]|div)>/i'], "\n", (string) $html) ?? (string) $html;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace("/\n{2,}/", "\n", preg_replace('/[ \t]+/', ' ', $text) ?? $text) ?? $text);

        return $text === '' ? null : $text;
    }
}
