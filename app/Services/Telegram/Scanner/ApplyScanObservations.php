<?php

namespace App\Services\Telegram\Scanner;

use App\Enums\CatalogChangeSource;
use App\Enums\ImportBatchSource;
use App\Enums\StockSync;
use App\Models\ImportBatch;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\SupplierOffer;
use App\Models\User;
use App\Services\CatalogImport\ImportBatchBuilder;
use App\Services\Procurement\ActiveOfferSelector;
use Illuminate\Support\Facades\DB;

/**
 * Records what a scan (or a forwarded message) saw at a supplier.
 *
 * Price and stock of items already linked to the catalog are facts, applied
 * at once, and the variants they feed re-pick their supplier. Anything that
 * needs a person goes into an import batch instead: items never seen before,
 * and linked items the supplier renamed.
 *
 * A sold-out item the bot lists without a price only marks a known offer out
 * of stock, keeping its last cost; one never seen before is left alone, as
 * there is nothing to buy or price yet.
 *
 * A full scan also notices what is gone: a linked item missing from enough
 * consecutive scans counts as out of stock. A forwarded message is never the
 * whole catalog, so it never marks anything missing.
 *
 * A scan of a verified supplier also changes the stock of the variants it
 * touched, without asking (see ActiveOfferSelector). Forwarded messages and
 * unverified suppliers only alert. When a large share of a verified
 * supplier's linked items sell out in one scan, the scan more likely misread
 * the bot than emptied the shelf, so that scan restocks but takes nothing
 * down, and says so.
 */
class ApplyScanObservations
{
    public function __construct(
        private readonly ActiveOfferSelector $selector,
        private readonly ImportBatchBuilder $builder,
    ) {}

    /**
     * @param  list<array{key: string, name: string, cost_credits: string|null, in_stock: bool}>  $observations
     * @return array{updated: int, out_of_stock: int, batch: ImportBatch|null, stock_sync: StockSync}
     */
    public function apply(Supplier $supplier, array $observations, bool $isFullCatalog, ImportBatchSource $source, ?User $user = null): array
    {
        [$touchedVariantIds, $forReview, $updated, $outOfStock, $linkedInStock, $linkedSoldOut] = DB::transaction(function () use ($supplier, $observations, $isFullCatalog): array {
            $offers = SupplierOffer::query()->where('supplier_id', $supplier->id)->lockForUpdate()->get()->keyBy('supplier_item_key');
            $linkedInStock = $offers->filter(fn (SupplierOffer $offer): bool => $offer->product_variant_id !== null && $offer->in_stock)->count();
            $linkedSoldOut = 0;
            $touched = [];
            $forReview = [];
            $updated = 0;
            $outOfStock = 0;
            $seen = [];

            foreach ($observations as $observation) {
                $seen[$observation['key']] = true;
                $offer = $offers->get($observation['key']);

                if ($offer === null) {
                    if ($observation['cost_credits'] === null) {
                        continue;
                    }

                    SupplierOffer::create([
                        'supplier_id' => $supplier->id,
                        'supplier_item_key' => $observation['key'],
                        'supplier_item_name' => $observation['name'],
                        'cost_credits' => $observation['cost_credits'],
                        'in_stock' => $observation['in_stock'],
                        'last_seen_at' => now(),
                        'last_changed_at' => now(),
                    ]);
                    $forReview[] = $observation;

                    continue;
                }

                $offer->fill([
                    'cost_credits' => $observation['cost_credits'] ?? $offer->cost_credits,
                    'in_stock' => $observation['in_stock'],
                    'missing_scan_count' => 0,
                    'last_seen_at' => now(),
                ]);

                // An unlinked offer just follows the listing; a linked one's
                // rename goes to review below and keeps its name until then.
                if ($offer->product_variant_id === null) {
                    $offer->supplier_item_name = $observation['name'];
                }

                if ($offer->isDirty(['cost_credits', 'in_stock'])) {
                    $offer->last_changed_at = now();
                    $updated++;

                    if ($offer->product_variant_id !== null) {
                        $touched[$offer->product_variant_id] = true;
                        $linkedSoldOut += $offer->isDirty('in_stock') && ! $offer->in_stock ? 1 : 0;
                    }
                }

                $offer->save();

                $isUnlinked = $offer->product_variant_id === null && $offer->ignored_at === null;
                $wasRenamed = $offer->product_variant_id !== null && $offer->supplier_item_name !== $observation['name'];

                if (($isUnlinked || $wasRenamed) && $observation['cost_credits'] !== null) {
                    $forReview[] = $observation;
                }
            }

            if ($isFullCatalog) {
                $threshold = (int) config('telegram.scanner.missing_scans_threshold');

                foreach ($offers as $offer) {
                    if (isset($seen[$offer->supplier_item_key]) || ! $offer->in_stock) {
                        continue;
                    }

                    $offer->missing_scan_count++;

                    if ($offer->missing_scan_count >= $threshold) {
                        $offer->in_stock = false;
                        $offer->last_changed_at = now();
                        $outOfStock++;

                        if ($offer->product_variant_id !== null) {
                            $touched[$offer->product_variant_id] = true;
                            $linkedSoldOut++;
                        }
                    }

                    $offer->save();
                }
            }

            return [array_keys($touched), $forReview, $updated, $outOfStock, $linkedInStock, $linkedSoldOut];
        });

        $stockSync = $this->stockSync($supplier, $source, $linkedInStock, $linkedSoldOut);

        foreach (ProductVariant::query()->whereKey($touchedVariantIds)->get() as $variant) {
            $this->selector->reselect($variant, CatalogChangeSource::Scan, $user, $stockSync);
        }

        $batch = $forReview === [] ? null : $this->builder->build($supplier, $source, $forReview, $user, false)->batch;

        return ['updated' => $updated, 'out_of_stock' => $outOfStock, 'batch' => $batch, 'stock_sync' => $stockSync];
    }

    /**
     * How far this run may change variant stock on its own.
     */
    private function stockSync(Supplier $supplier, ImportBatchSource $source, int $linkedInStock, int $linkedSoldOut): StockSync
    {
        if ($source !== ImportBatchSource::Scan || ! $supplier->is_verified) {
            return StockSync::AlertOnly;
        }

        $isMassSellOut = $linkedSoldOut >= (int) config('telegram.scanner.mass_sell_out.min_items')
            && $linkedSoldOut > $linkedInStock * (float) config('telegram.scanner.mass_sell_out.share');

        return $isMassSellOut ? StockSync::RestockOnly : StockSync::Apply;
    }
}
