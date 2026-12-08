<?php

namespace App\Models;

use App\Casts\MoneyNpr;
use App\Casts\WalletCredits;
use App\Enums\PriceSnapshotSource;
use App\Enums\ProductType;
use Database\Factories\ProductVariantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $product_id
 * @property string $name
 * @property string|null $details
 * @property string|null $hidden_description
 * @property int|null $terms_preset_id The preset whose body `hidden_description` copies; null for terms written by hand.
 * @property float $price_npr
 * @property bool $in_stock
 * @property Carbon|null $auto_out_of_stock_at When a verified supplier's scan took the variant off sale; null when an admin set the stock.
 * @property float $purchase_price_npr
 * @property int|null $supplier_id
 * @property string|null $supplier_cost_credits
 * @property int|null $pinned_supplier_offer_id
 * @property bool $show_pricing
 * @property int|null $validity_months
 * @property list<string>|null $colors
 * @property list<string>|null $sizes
 * @property float|null $weight_kg
 * @property bool $ships_individually
 * @property int|null $advance_payment_percent
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Product $product
 * @property Supplier|null $supplier
 * @property TermsPreset|null $termsPreset
 */
#[Fillable(['product_id', 'name', 'details', 'hidden_description', 'terms_preset_id', 'price_npr', 'in_stock', 'purchase_price_npr', 'supplier_id', 'supplier_cost_credits', 'show_pricing', 'validity_months', 'colors', 'sizes', 'weight_kg', 'ships_individually', 'advance_payment_percent'])]
class ProductVariant extends Model
{
    /** @use HasFactory<ProductVariantFactory> */
    use HasFactory;

    /**
     * Match the column default, so a variant built in memory is in stock.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'in_stock' => true,
    ];

    /**
     * The wholesale cost is internal margin data that no storefront, cart, or
     * checkout screen ever renders, yet variants are serialized into the Inertia
     * page payload on all of them — where anything present is readable from the
     * HTML source. Hiding it here keeps it out by default; the admin screens
     * that genuinely display it opt back in with `makeVisible()`.
     *
     * The supplier and its credit cost are the same kind of procurement
     * data, so they are hidden alongside it.
     *
     * The members-only description is hidden for a different reason: it is
     * for signed-in customers only, and the product page reveals it for them
     * with `makeVisible()`, as it does the product's own. Its preset link is
     * admin bookkeeping and stays hidden alongside it.
     *
     * @var list<string>
     */
    protected $hidden = ['purchase_price_npr', 'supplier_id', 'supplier_cost_credits', 'pinned_supplier_offer_id', 'hidden_description', 'terms_preset_id', 'auto_out_of_stock_at'];

    /**
     * Every procurement field an admin screen opts back in to.
     *
     * @var list<string>
     */
    public const PROCUREMENT_FIELDS = ['purchase_price_npr', 'supplier_id', 'supplier_cost_credits', 'pinned_supplier_offer_id'];

    /**
     * Keep the product's `has_variant_in_stock` in step whenever a variant's
     * stock changes, is added or is removed.
     */
    protected static function booted(): void
    {
        // Any stock change that does not set the flag itself is a person's
        // decision, so a later scan must not undo it.
        static::saving(function (ProductVariant $variant): void {
            if ($variant->isDirty('in_stock') && ! $variant->isDirty('auto_out_of_stock_at')) {
                $variant->auto_out_of_stock_at = null;
            }

            $variant->keepTermsInStepWithPreset();
        });

        static::saved(function (ProductVariant $variant): void {
            if ($variant->wasRecentlyCreated || $variant->wasChanged('in_stock')) {
                Product::query()->whereKey($variant->product_id)->first()?->refreshVariantStock();
            }
        });

        static::deleted(fn (ProductVariant $variant) => Product::query()->whereKey($variant->product_id)->first()?->refreshVariantStock());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price_npr' => MoneyNpr::class,
            'purchase_price_npr' => MoneyNpr::class,
            'supplier_cost_credits' => WalletCredits::class,
            'validity_months' => 'integer',
            'in_stock' => 'boolean',
            'auto_out_of_stock_at' => 'datetime',
            'show_pricing' => 'boolean',
            'colors' => 'array',
            'sizes' => 'array',
            'weight_kg' => 'decimal:2',
            'ships_individually' => 'boolean',
            'advance_payment_percent' => 'integer',
        ];
    }

    /**
     * The advance payment owed up front for one unit of this variant, in NPR,
     * derived from its configured advance percentage of the selling price.
     */
    public function advancePaymentNpr(): float
    {
        if (! $this->advance_payment_percent) {
            return 0.0;
        }

        return round($this->price_npr * $this->advance_payment_percent / 100, 2);
    }

    /**
     * Linking a preset copies its body in. Changing the text of a linked
     * variant any other way (the admin form, the Telegram bot, a merge) makes
     * it the variant's own: the link is dropped so a later preset edit cannot
     * overwrite it.
     */
    private function keepTermsInStepWithPreset(): void
    {
        if ($this->terms_preset_id === null || ! $this->isDirty(['terms_preset_id', 'hidden_description'])) {
            return;
        }

        $preset = $this->termsPreset()->first();

        if ($this->isDirty('terms_preset_id')) {
            $this->hidden_description = $preset?->body;

            return;
        }

        if ($this->isDirty('hidden_description') && $this->hidden_description !== $preset?->body) {
            $this->terms_preset_id = null;
        }
    }

    /**
     * Whether this variant can be bought now: it is in stock, its product is
     * listed, and it has a price the shopper can see. Callers must load
     * `product` with its `type`, and the variant's `show_pricing`.
     */
    public function isPurchasable(): bool
    {
        return $this->in_stock
            && ! $this->isPriceOnRequest()
            && $this->product?->isPurchasable() === true;
    }

    /**
     * Whether the shopper must ask for this variant's price instead of buying
     * it online: its price is hidden and it is not a service.
     *
     * A service is ordered first and priced once the work is scoped, so its
     * hidden price is no bar to ordering. Any other variant with a hidden
     * price would be charged an amount the shopper never saw.
     */
    public function isPriceOnRequest(): bool
    {
        return ! $this->show_pricing && $this->product?->type !== ProductType::Service;
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Who this variant is bought from; the supplier's wallet pays for it.
     *
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * The reusable terms this variant's members-only details come from.
     *
     * @return BelongsTo<TermsPreset, $this>
     */
    public function termsPreset(): BelongsTo
    {
        return $this->belongsTo(TermsPreset::class);
    }

    /**
     * Every supplier's offer for this variant.
     *
     * @return HasMany<SupplierOffer, $this>
     */
    public function supplierOffers(): HasMany
    {
        return $this->hasMany(SupplierOffer::class);
    }

    /**
     * The offer an admin pinned, which the automatic cheapest-offer choice
     * never overrides.
     *
     * @return BelongsTo<SupplierOffer, $this>
     */
    public function pinnedSupplierOffer(): BelongsTo
    {
        return $this->belongsTo(SupplierOffer::class, 'pinned_supplier_offer_id');
    }

    /**
     * @return HasMany<VariantPriceSnapshot, $this>
     */
    public function priceSnapshots(): HasMany
    {
        return $this->hasMany(VariantPriceSnapshot::class);
    }

    /**
     * @return HasOne<VariantPriceSnapshot, $this>
     */
    public function latestCalculatorSnapshot(): HasOne
    {
        return $this->hasOne(VariantPriceSnapshot::class)
            ->ofMany(['id' => 'max'], fn ($query) => $query->where('source', PriceSnapshotSource::Calculator));
    }

    /**
     * @return HasMany<WalletPurchase, $this>
     */
    public function walletPurchases(): HasMany
    {
        return $this->hasMany(WalletPurchase::class);
    }
}
