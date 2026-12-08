<?php

namespace App\Services\Procurement;

use App\Enums\CatalogChangeSource;
use App\Enums\StockSync;
use App\Events\ActiveOfferChanged;
use App\Events\OfferCostChanged;
use App\Events\VariantOffersExhausted;
use App\Events\VariantOffersRestocked;
use App\Models\CatalogAuditLog;
use App\Models\ProductVariant;
use App\Models\SupplierOffer;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Decides which supplier offer a variant buys from.
 *
 * A pinned offer always wins, in stock or not, because an admin chose it on
 * purpose. Otherwise the cheapest offer in stock wins, the older offer breaking
 * a tie so the choice does not flip between equal prices.
 *
 * The variant's `supplier_id` and `supplier_cost_credits` follow the winner.
 * The selling price never changes here: a cost change is announced through an
 * event, and the admin decides.
 *
 * The variant's own stock follows its offers only when the caller allows it,
 * which a verified supplier's scan does (see StockSync):
 *
 * - It goes out of stock once no offer, from any supplier, is in stock.
 * - It comes back only if a scan took it down, never if an admin did, and only
 *   when a verified supplier has it: an unverified supplier's word is not
 *   enough to put a variant back on sale.
 *
 * Otherwise an empty shelf or a restock is only announced, and the admin
 * decides. Either way the event goes out, saying whether it was applied.
 */
class ActiveOfferSelector
{
    /**
     * Point the variant at its winning offer and announce what changed.
     *
     * Returns the winning offer, or null when the variant has no offers or
     * none is in stock. With no offers the variant's supplier is left alone,
     * so a supplier assigned by hand before offers existed keeps working.
     */
    public function reselect(ProductVariant $variant, CatalogChangeSource $source, ?User $user = null, StockSync $stockSync = StockSync::AlertOnly): ?SupplierOffer
    {
        return DB::transaction(function () use ($variant, $source, $user, $stockSync): ?SupplierOffer {
            $variant = ProductVariant::query()->whereKey($variant->getKey())->lockForUpdate()->firstOrFail();
            $offers = $variant->supplierOffers()->with('supplier:id,name,is_verified')->get();

            if ($offers->isEmpty()) {
                return null;
            }

            $this->followStock($variant, $offers, $source, $user, $stockSync);

            $winner = $offers->firstWhere('id', $variant->pinned_supplier_offer_id)
                ?? $offers->where('in_stock', true)
                    ->sortBy([
                        fn (SupplierOffer $a, SupplierOffer $b): int => $a->getRawOriginal('cost_credits') <=> $b->getRawOriginal('cost_credits'),
                        fn (SupplierOffer $a, SupplierOffer $b): int => $a->id <=> $b->id,
                    ])
                    ->first();

            if ($winner === null) {
                return null;
            }

            $before = ['supplier_id' => $variant->supplier_id, 'supplier_cost_credits' => $variant->supplier_cost_credits];

            $variant->supplier_id = $winner->supplier_id;
            $variant->supplier_cost_credits = $winner->cost_credits;

            if (! $variant->isDirty(['supplier_id', 'supplier_cost_credits'])) {
                return $winner;
            }

            $variant->save();

            CatalogAuditLog::record($variant, 'active_offer_changed', $source, $user, $before, [
                'supplier_id' => $variant->supplier_id,
                'supplier_cost_credits' => $variant->supplier_cost_credits,
                'supplier_offer_id' => $winner->id,
            ]);

            if ($before['supplier_id'] !== $winner->supplier_id) {
                ActiveOfferChanged::dispatch($variant, $winner, $before['supplier_id']);
            } else {
                OfferCostChanged::dispatch($variant, $winner, $before['supplier_cost_credits']);
            }

            return $winner;
        });
    }

    /**
     * Bring the variant's stock in line with its offers, or announce that it
     * is out of line.
     *
     * @param  Collection<int, SupplierOffer>  $offers
     */
    private function followStock(ProductVariant $variant, Collection $offers, CatalogChangeSource $source, ?User $user, StockSync $stockSync): void
    {
        $inStock = $offers->where('in_stock', true)
            ->sortBy([
                fn (SupplierOffer $a, SupplierOffer $b): int => $b->supplier->is_verified <=> $a->supplier->is_verified,
                fn (SupplierOffer $a, SupplierOffer $b): int => $a->getRawOriginal('cost_credits') <=> $b->getRawOriginal('cost_credits'),
                fn (SupplierOffer $a, SupplierOffer $b): int => $a->id <=> $b->id,
            ]);

        if ($variant->in_stock && $inStock->isEmpty()) {
            $applied = $stockSync->mayMarkOutOfStock();

            if ($applied) {
                $this->setStock($variant, false, $source, $user);
            }

            VariantOffersExhausted::dispatch($variant, $applied);

            return;
        }

        if (! $variant->in_stock && ($offer = $inStock->first()) !== null) {
            $applied = $stockSync->mayRestock()
                && $variant->auto_out_of_stock_at !== null
                && $offer->supplier->is_verified;

            if ($applied) {
                $this->setStock($variant, true, $source, $user);
            }

            VariantOffersRestocked::dispatch($variant, $offer, $applied);
        }
    }

    private function setStock(ProductVariant $variant, bool $inStock, CatalogChangeSource $source, ?User $user): void
    {
        $variant->in_stock = $inStock;
        $variant->auto_out_of_stock_at = $inStock ? null : now();
        $variant->save();

        CatalogAuditLog::record($variant, $inStock ? 'variant_restocked' : 'variant_marked_out_of_stock', $source, $user, ['in_stock' => ! $inStock], ['in_stock' => $inStock]);
    }
}
