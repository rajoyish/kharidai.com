<?php

namespace App\Services\CatalogImport;

use App\Enums\ImportBatchStatus;
use App\Enums\ImportItemDecision;
use App\Enums\ImportItemKind;
use App\Enums\ImportItemStatus;
use App\Models\ImportBatchItem;
use App\Models\Product;
use App\Models\SupplierOffer;
use Illuminate\Support\Collection;

/**
 * Turns the waiting new items of every pending batch, from every supplier,
 * into one clean set of recommendations:
 *
 * 1. **One product per product.** Items whose proposed titles share a key
 *    (CatalogNames) are one product. When the catalog has it, every item
 *    becomes a variant of it. Otherwise exactly one item, the earliest, is
 *    the "New product" and every other item is a "New variant" of the same
 *    proposed product; each carries the leader's product copy, so approval
 *    puts them all on one product whichever is approved first.
 * 2. **One variant per variant.** Items whose variant names share a key under
 *    one product are one variant. A matching catalog variant is linked. Two
 *    suppliers' items become two offers of one variant, so the existing
 *    offer selection buys from the cheapest. One supplier can sell a variant
 *    only once: its cheapest in-stock item is kept and the rest are skipped.
 * 3. **The admin decides last.** Only decisions the system made (no decision
 *    yet, or the one this class or the AI filled in) are changed. An item the
 *    admin decided keeps its decision and still counts, so others group with
 *    it. An AI link to a catalog variant is kept as the AI chose it.
 *
 * A variant that differs from another supplier's only by a label in
 * parentheses ("12M" and "12M (Link)") is not merged, since names cannot
 * tell a missing label from a different plan; both are flagged for the
 * admin instead.
 *
 * Items with no proposed listing (a plain scan) and sold-out items that match
 * nothing are left alone. It runs after every batch is built and after the
 * AI fills in its decisions, so uploads, scans and AI runs end up the same.
 */
class CatalogConsolidator
{
    public function __construct(private readonly CatalogNames $names) {}

    /**
     * @return array{changed: int, products: int, skipped: int}
     */
    public function consolidate(): array
    {
        $items = ImportBatchItem::query()
            ->with('batch:id,supplier_id')
            ->where('kind', ImportItemKind::New)
            ->where('status', ImportItemStatus::Pending)
            ->whereHas('batch', fn ($query) => $query->where('status', ImportBatchStatus::Pending))
            ->orderBy('id')
            ->get()
            ->filter(fn (ImportBatchItem $item): bool => $this->hasListing($item));

        $catalog = $this->catalogProducts();
        $stats = ['changed' => 0, 'products' => 0, 'skipped' => 0];

        foreach ($items->groupBy(fn (ImportBatchItem $item): string => $this->names->productKey((string) $item->payload['product']['title'], $item->payload['product']['type'] ?? null)) as $key => $group) {
            $plans = $this->planGroup($group, $catalog[$key] ?? null);
            $stats['products']++;

            foreach ($plans as $plan) {
                $stats['skipped'] += $plan['decision'] === ImportItemDecision::Skip ? 1 : 0;
                $stats['changed'] += $this->store($plan) ? 1 : 0;
            }
        }

        return $stats;
    }

    /**
     * Decide every system-owned item of one product.
     *
     * @param  Collection<int, ImportBatchItem>  $group
     * @return list<array{item: ImportBatchItem, decision: ImportItemDecision|null, target_product_id: int|null, target_variant_id: int|null, product: array<string, mixed>, variant_name: string, role: string, note: string|null}>
     */
    private function planGroup(Collection $group, ?Product $existing): array
    {
        $title = $existing->title ?? $this->names->canonicalTitle((string) $group->first()->payload['product']['title']);

        /** @var array<string, array{name: string, variant_id: int|null, suppliers: array<int, numeric-string|ImportBatchItem>}> $claims variant key => who has it */
        $claims = [];

        foreach ($existing->variants ?? [] as $variant) {
            $claims[$this->names->variantKey($title, $variant->name)] = [
                'name' => $variant->name,
                'variant_id' => $variant->id,
                'suppliers' => $variant->supplierOffers->mapWithKeys(fn (SupplierOffer $offer): array => [$offer->supplier_id => $this->numeric($offer->cost_credits)])->all(),
            ];
        }

        // What the admin (or an AI link) already settled counts first.
        foreach ($group->reject(fn (ImportBatchItem $item): bool => $this->isOpen($item)) as $item) {
            if (in_array($item->decision, [ImportItemDecision::Link, ImportItemDecision::NewVariant, ImportItemDecision::NewProduct], true)) {
                $this->claim($claims, $this->variantKeyOf($item), (string) $item->payload['variant']['name'], $item->target_variant_id, $item);
            }
        }

        $open = $group->filter(fn (ImportBatchItem $item): bool => $this->isOpen($item))
            ->sortBy([
                fn (ImportBatchItem $a, ImportBatchItem $b): int => $this->variantKeyOf($a) <=> $this->variantKeyOf($b),
                fn (ImportBatchItem $a, ImportBatchItem $b): int => (int) $a->isSoldOut() <=> (int) $b->isSoldOut(),
                fn (ImportBatchItem $a, ImportBatchItem $b): int => bccomp($this->costOf($a), $this->costOf($b), 8),
                fn (ImportBatchItem $a, ImportBatchItem $b): int => $a->id <=> $b->id,
            ]);

        // A variant is named once: by the catalog, else by its earliest proposal,
        // so names never flip with prices.
        foreach ($group->sortBy('id') as $item) {
            $claims[$this->variantKeyOf($item)] ??= ['name' => (string) $item->payload['variant']['name'], 'variant_id' => null, 'suppliers' => []];
        }

        $plans = [];

        foreach ($open as $item) {
            $plans[] = $this->planItem($item, $title, $existing, $claims);
        }

        return $this->noteNearMatches($this->pickLeader($plans, $group, $existing), $group, $existing, $title);
    }

    /**
     * @param  array<string, array{name: string, variant_id: int|null, suppliers: array<int, numeric-string|ImportBatchItem>}>  $claims
     * @return array{item: ImportBatchItem, decision: ImportItemDecision|null, target_product_id: int|null, target_variant_id: int|null, product: array<string, mixed>, variant_name: string, role: string, note: string|null}
     */
    private function planItem(ImportBatchItem $item, string $title, ?Product $existing, array &$claims): array
    {
        $supplierId = (int) $item->batch->supplier_id;
        $variantKey = $this->variantKeyOf($item);
        $claim = $claims[$variantKey] ?? null;
        $variantId = $claim['variant_id'] ?? null;
        $otherSuppliers = array_diff_key($claim['suppliers'] ?? [], [$supplierId => true]);
        $cost = $this->costOf($item);
        $plan = [
            'item' => $item,
            'decision' => null,
            'target_product_id' => null,
            'target_variant_id' => null,
            'product' => (array) $item->payload['product'],
            'variant_name' => $claim['name'] ?? (string) $item->payload['variant']['name'],
            'role' => 'undecided',
            'note' => null,
        ];

        // This supplier already has the variant: keep its cheaper offer.
        if (isset($claim['suppliers'][$supplierId])) {
            $kept = $claim['suppliers'][$supplierId];
            $keptCost = $kept instanceof ImportBatchItem ? $this->costOf($kept) : $kept;

            if (bccomp($cost, $keptCost, 8) >= 0) {
                return [...$plan, 'decision' => ImportItemDecision::Skip, 'role' => 'duplicate', 'note' => "Same variant as \"{$claim['name']}\", which this supplier already offers for ".$this->credits($keptCost).' credits. A supplier sells a variant once, so the cheaper offer is kept.'];
            }

            return [...$plan, 'role' => 'cheaper', 'note' => "Same variant as \"{$claim['name']}\" and cheaper than this supplier's other offer of it (".$this->credits($keptCost).' credits). A supplier sells a variant once: skip the pricier one and pick this.'];
        }

        if ($item->isSoldOut()) {
            return $variantId !== null
                ? [...$plan, 'decision' => ImportItemDecision::Link, 'target_variant_id' => $variantId, 'role' => 'link', 'note' => "Same variant as the catalog's \"{$plan['variant_name']}\"."]
                : $plan;
        }

        $this->claim($claims, $variantKey, $plan['variant_name'], $variantId, $item);

        if ($variantId !== null) {
            return [...$plan, 'decision' => ImportItemDecision::Link, 'target_variant_id' => $variantId, 'role' => 'link', 'note' => "Same variant as the catalog's \"{$plan['variant_name']}\". The cheapest supplier offer is the one bought from."];
        }

        $sharedNote = $otherSuppliers !== [] ? "Another supplier offers the same variant \"{$plan['variant_name']}\"; approval makes both offers of one variant and the cheapest is bought from." : null;

        return $existing !== null
            ? [...$plan, 'decision' => ImportItemDecision::NewVariant, 'target_product_id' => $existing->id, 'product' => [...$plan['product'], 'title' => $existing->title, 'type' => $existing->type->value], 'role' => 'variant', 'note' => $sharedNote]
            : [...$plan, 'decision' => ImportItemDecision::NewVariant, 'role' => 'variant', 'note' => $sharedNote];
    }

    /**
     * Flag a variant that is likely the same as another one of the product
     * but named with or without a label: "Adobe Express - 12M (Link)" from one
     * supplier and "Adobe Express - 12M" from another. Names alone cannot
     * settle it ("1M" next to "1M (Family Key)" is a different plan), so
     * nothing is merged: both get a note, and the admin links them if the
     * plans are the same.
     *
     * It applies only when the product has exactly those two variants of that
     * plan, one labelled and one not, from different suppliers (or the
     * catalog). Three or more, or two from one supplier, are real choices.
     *
     * @param  list<array{item: ImportBatchItem, decision: ImportItemDecision|null, target_product_id: int|null, target_variant_id: int|null, product: array<string, mixed>, variant_name: string, role: string, note: string|null}>  $plans
     * @param  Collection<int, ImportBatchItem>  $group
     * @return list<array{item: ImportBatchItem, decision: ImportItemDecision|null, target_product_id: int|null, target_variant_id: int|null, product: array<string, mixed>, variant_name: string, role: string, note: string|null}>
     */
    private function noteNearMatches(array $plans, Collection $group, ?Product $existing, string $title): array
    {
        /** @var array<string, array{name: string, base: string, labelled: bool, sources: array<string, true>}> $variants */
        $variants = [];
        $add = function (string $productTitle, string $name, string $source) use (&$variants): string {
            $key = $this->names->variantKey($productTitle, $name);
            $base = $this->names->variantKey($productTitle, $this->names->withoutLabel($name));
            $variants[$key] ??= ['name' => $name, 'base' => $base, 'labelled' => $key !== $base, 'sources' => []];
            $variants[$key]['sources'][$source] = true;

            return $key;
        };

        foreach ($existing->variants ?? [] as $variant) {
            $add($title, $variant->name, 'catalog');
        }

        $planned = collect($plans)->keyBy(fn (array $plan): int => $plan['item']->id);
        $keysByItem = [];

        foreach ($group as $item) {
            $plan = $planned[$item->id] ?? null;
            $decision = $plan === null ? $item->decision : $plan['decision'];

            if ($decision === ImportItemDecision::Skip || ($plan !== null && $decision === null)) {
                continue;
            }

            $name = $plan['variant_name'] ?? (string) $item->payload['variant']['name'];
            $keysByItem[$item->id] = $add((string) $item->payload['product']['title'], $name, 'supplier:'.$item->batch->supplier_id);
        }

        $partners = [];

        foreach (collect($variants)->groupBy('base', preserveKeys: true) as $pair) {
            $labelled = $pair->where('labelled', true);
            $bare = $pair->where('labelled', false);

            if ($pair->count() !== 2 || $labelled->count() !== 1 || $bare->count() !== 1) {
                continue;
            }

            [$first, $second] = $pair->values()->all();

            if (array_intersect_key($first['sources'], $second['sources']) !== []) {
                continue;
            }

            [$firstKey, $secondKey] = $pair->keys()->all();
            $partners[$firstKey] = ['name' => $second['name'], 'in_catalog' => isset($second['sources']['catalog'])];
            $partners[$secondKey] = ['name' => $first['name'], 'in_catalog' => isset($first['sources']['catalog'])];
        }

        return array_map(function (array $plan) use ($partners, $keysByItem): array {
            $partner = $partners[$keysByItem[$plan['item']->id] ?? ''] ?? null;

            if ($partner === null) {
                return $plan;
            }

            $note = $partner['in_catalog']
                ? "Possibly the same variant as the catalog's \"{$partner['name']}\": the names differ only by a label. If the plans are the same, link this item to that variant instead."
                : "Possibly the same variant as \"{$partner['name']}\" from another supplier: the names differ only by a label. If the plans are the same, approve one, then link the other to its variant.";

            return [...$plan, 'note' => trim(($plan['note'] ?? '').' '.$note)];
        }, $plans);
    }

    /**
     * With no catalog product, the earliest item that adds to the product
     * becomes the one "New product"; the rest are its variants and carry its
     * product copy.
     *
     * @param  list<array{item: ImportBatchItem, decision: ImportItemDecision|null, target_product_id: int|null, target_variant_id: int|null, product: array<string, mixed>, variant_name: string, role: string, note: string|null}>  $plans
     * @param  Collection<int, ImportBatchItem>  $group
     * @return list<array{item: ImportBatchItem, decision: ImportItemDecision|null, target_product_id: int|null, target_variant_id: int|null, product: array<string, mixed>, variant_name: string, role: string, note: string|null}>
     */
    private function pickLeader(array $plans, Collection $group, ?Product $existing): array
    {
        if ($existing !== null) {
            return $plans;
        }

        $adminLeader = $group->first(fn (ImportBatchItem $item): bool => ! $this->isOpen($item) && $item->decision === ImportItemDecision::NewProduct);
        $creators = collect($plans)->filter(fn (array $plan): bool => $plan['decision'] === ImportItemDecision::NewVariant)->sortBy(fn (array $plan): int => $plan['item']->id);
        $leader = $adminLeader ?? $creators->first()['item'] ?? null;

        if ($leader === null) {
            return $plans;
        }

        // An admin's choice keeps its exact title; the system's leader takes the canonical one.
        $copy = (array) $leader->payload['product'];
        $copy['title'] = $leader->is($adminLeader) ? (string) $copy['title'] : $this->names->canonicalTitle((string) $copy['title']);

        return array_map(function (array $plan) use ($leader, $copy): array {
            if ($plan['item']->is($leader)) {
                return [...$plan, 'decision' => ImportItemDecision::NewProduct, 'product' => $copy, 'role' => 'product'];
            }

            return [...$plan, 'product' => $copy];
        }, $plans);
    }

    /**
     * Save a plan, unless it changes nothing.
     *
     * @param  array{item: ImportBatchItem, decision: ImportItemDecision|null, target_product_id: int|null, target_variant_id: int|null, product: array<string, mixed>, variant_name: string, role: string, note: string|null}  $plan
     */
    private function store(array $plan): bool
    {
        $item = $plan['item'];
        $payload = $item->payload;
        $payload['product'] = $plan['product'];
        $payload['variant'] = [...(array) $payload['variant'], 'name' => $plan['variant_name']];
        $payload['consolidation'] = ['role' => $plan['role'], 'product' => (string) $plan['product']['title'], 'note' => $plan['note']];
        $payload['auto'] = ['decision' => $plan['decision']?->value, 'target_product_id' => $plan['target_product_id'], 'target_variant_id' => $plan['target_variant_id']];

        $item->fill([
            'payload' => $payload,
            'decision' => $plan['decision'],
            'target_product_id' => $plan['target_product_id'],
            'target_variant_id' => $plan['target_variant_id'],
        ]);

        if (! $item->isDirty()) {
            return false;
        }

        $item->save();

        return true;
    }

    /**
     * Whether the system may (re)decide the item: it has no decision, or the
     * one it has is what this class filled in. An admin's decision, and the
     * AI's link or new variant of a catalog product (matched by meaning, not
     * by name), stay.
     */
    public function isOpen(ImportBatchItem $item): bool
    {
        if ($item->decision === null) {
            return true;
        }

        $auto = $item->payload['auto'] ?? $this->earlierAiDecision($item);

        if (! is_array($auto) || ($auto['decision'] ?? null) !== $item->decision->value
            || ($auto['target_product_id'] ?? null) !== $item->target_product_id
            || ($auto['target_variant_id'] ?? null) !== $item->target_variant_id) {
            return false;
        }

        // The AI's match to a catalog variant or product was made by
        // meaning, not by name: it stays.
        $isCatalogMatch = $item->decision === ImportItemDecision::Link
            || ($item->decision === ImportItemDecision::NewVariant && $item->target_product_id !== null);

        return ! $isCatalogMatch || array_key_exists('consolidation', $item->payload);
    }

    /**
     * What AI enrichment filled in before decisions carried their own marker:
     * the item's decision when it is exactly the AI's recorded proposal, as
     * that code set it. Null for anything else, which an admin chose.
     *
     * @return array{decision: string, target_product_id: int|null, target_variant_id: int|null}|null
     */
    private function earlierAiDecision(ImportBatchItem $item): ?array
    {
        return match ($item->payload['ai']['decision'] ?? null) {
            'new_product' => ['decision' => ImportItemDecision::NewProduct->value, 'target_product_id' => null, 'target_variant_id' => null],
            'new_variant' => ['decision' => ImportItemDecision::NewVariant->value, 'target_product_id' => $item->target_product_id, 'target_variant_id' => null],
            'link' => ['decision' => ImportItemDecision::Link->value, 'target_product_id' => null, 'target_variant_id' => $item->target_variant_id],
            default => null,
        };
    }

    /**
     * @param  array<string, array{name: string, variant_id: int|null, suppliers: array<int, numeric-string|ImportBatchItem>}>  $claims
     */
    private function claim(array &$claims, string $variantKey, string $name, ?int $variantId, ImportBatchItem $item): void
    {
        $claims[$variantKey] ??= ['name' => $name, 'variant_id' => $variantId, 'suppliers' => []];
        $claims[$variantKey]['suppliers'][(int) $item->batch->supplier_id] ??= $item;
    }

    /**
     * The variant key under the item's own proposed title, which strips that
     * title (or its alias) from the name, so it compares with catalog
     * variants keyed under the canonical title.
     */
    private function variantKeyOf(ImportBatchItem $item): string
    {
        return $this->names->variantKey((string) $item->payload['product']['title'], (string) $item->payload['variant']['name']);
    }

    /**
     * Catalog products new items may join, by product key: visible ones and
     * those with supplier offers. Products retired by `catalog:reset` stay out.
     *
     * @return array<string, Product>
     */
    private function catalogProducts(): array
    {
        $products = [];

        Product::query()
            ->where(fn ($query) => $query->where('is_visible', true)->orWhereHas('variants.supplierOffers'))
            ->with(['variants:id,product_id,name', 'variants.supplierOffers:id,product_variant_id,supplier_id,cost_credits'])
            ->orderBy('id')
            ->get(['id', 'title', 'type'])
            ->each(function (Product $product) use (&$products): void {
                $products[$this->names->productKey($product->title, $product->type)] ??= $product;
            });

        return $products;
    }

    private function hasListing(ImportBatchItem $item): bool
    {
        return filled($item->payload['product']['title'] ?? null) && filled($item->payload['variant']['name'] ?? null);
    }

    /**
     * @return numeric-string
     */
    private function costOf(ImportBatchItem $item): string
    {
        return $this->numeric($item->payload['cost_credits'] ?? null);
    }

    /**
     * @return numeric-string
     */
    private function numeric(mixed $value): string
    {
        $value = (string) $value;

        return is_numeric($value) ? $value : '0';
    }

    private function credits(string $credits): string
    {
        return rtrim(rtrim($credits, '0'), '.');
    }
}
