<?php

namespace App\Models;

use App\Casts\WalletCredits;
use Carbon\CarbonImmutable;
use Database\Factories\SupplierOfferFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One supplier's price, in credits, for an item, and whether they have it.
 *
 * Offers are matched to a variant; the variant buys from the cheapest offer in
 * stock unless an admin pins another (see ActiveOfferSelector). An offer with
 * no variant has been seen at the supplier but not yet linked to the catalog.
 *
 * @property int $id
 * @property int $supplier_id
 * @property int|null $product_variant_id
 * @property string $supplier_item_key
 * @property string $supplier_item_name
 * @property string $cost_credits
 * @property bool $in_stock
 * @property int $missing_scan_count
 * @property CarbonImmutable|null $last_seen_at
 * @property CarbonImmutable|null $last_changed_at
 * @property CarbonImmutable|null $ignored_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property Supplier $supplier
 * @property ProductVariant|null $variant
 */
#[Fillable(['supplier_id', 'product_variant_id', 'supplier_item_key', 'supplier_item_name', 'cost_credits', 'in_stock', 'missing_scan_count', 'last_seen_at', 'last_changed_at', 'ignored_at'])]
class SupplierOffer extends Model
{
    /** @use HasFactory<SupplierOfferFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cost_credits' => WalletCredits::class,
            'in_stock' => 'boolean',
            'missing_scan_count' => 'integer',
            'last_seen_at' => 'datetime',
            'last_changed_at' => 'datetime',
            'ignored_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}
