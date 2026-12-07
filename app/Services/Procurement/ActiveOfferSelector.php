<?php

namespace App\Services\Procurement;

use App\Enums\CatalogChangeSource;
use App\Events\ActiveOfferChanged;
use App\Events\OfferCostChanged;
use App\Events\VariantOffersExhausted;
use App\Events\VariantOffersRestocked;
use App\Models\CatalogAuditLog;
use App\Models\ProductVariant;
use App\Models\SupplierOffer;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Decides which supplier offer a variant buys from.
 *
 * A pinned offer always wins, in stock or not, because an admin chose it on
 * purpose. Otherwise the cheapest offer in stock wins, the older offer breaking
 * a tie so the choice does not flip between equal prices.
 *
 * The variant's `supplier_id` and `supplier_cost_credits` follow the winner.
 * The selling price and the variant's own stock never change here: a cost
 * change, an empty shelf or a restock is announced through an event, and the
 * admin decides.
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
    public function reselect(ProductVariant $variant, CatalogChangeSource $source, ?User $user = null): ?SupplierOffer
    {
        return DB::transaction(function () use ($variant, $source, $user): ?SupplierOffer {
            $variant = ProductVariant::query()->whereKey($variant->getKey())->lockForUpdate()->firstOrFail();
            $offers = $variant->supplierOffers()->get();

            if ($offers->isEmpty()) {
                return null;
            }

            $winner = $offers->firstWhere('id', $variant->pinned_supplier_offer_id)
                ?? $offers->where('in_stock', true)
                    ->sortBy([
                        fn (SupplierOffer $a, SupplierOffer $b): int => $a->getRawOriginal('cost_credits') <=> $b->getRawOriginal('cost_credits'),
                        fn (SupplierOffer $a, SupplierOffer $b): int => $a->id <=> $b->id,
                    ])
                    ->first();

            if ($winner === null) {
                if ($variant->in_stock) {
                    VariantOffersExhausted::dispatch($variant);
                }

                return null;
            }

            if (! $variant->in_stock && $winner->in_stock) {
                VariantOffersRestocked::dispatch($variant, $winner);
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
}
