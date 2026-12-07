<?php

namespace App\Models;

use App\Enums\ProductType;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property ProductType $type
 * @property string $title
 * @property string|null $description
 * @property string|null $hidden_description
 * @property string|null $image
 * @property string|null $image_alt
 * @property string|null $seo_title
 * @property string|null $seo_description
 * @property bool $in_stock
 * @property bool $has_variant_in_stock
 * @property bool $is_visible
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string|null $slug
 */
#[Fillable(['type', 'title', 'slug', 'description', 'hidden_description', 'image', 'image_alt', 'seo_title', 'seo_description', 'in_stock', 'is_visible'])]
#[Hidden(['hidden_description'])] // members-only content: never serializes to guests; revealed via makeVisible() for authenticated viewers and the admin form
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    /**
     * Match the column default, so a product built in memory is stocked
     * before it is saved and refreshed.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'has_variant_in_stock' => true,
    ];

    protected static function booted(): void
    {
        static::saving(function (Product $product) {
            if (empty($product->slug) || $product->isDirty('title')) {
                $slug = Str::slug($product->title);
                $originalSlug = $slug;
                $count = 1;
                while (static::where('slug', $slug)->where('id', '!=', $product->id)->exists()) {
                    $slug = "{$originalSlug}-{$count}";
                    $count++;
                }
                $product->slug = $slug;
            }
        });

        static::saved(fn () => Category::flushStorefrontNavigationCache());
        static::deleted(fn () => Category::flushStorefrontNavigationCache());
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    protected function casts(): array
    {
        return [
            'type' => ProductType::class,
            'in_stock' => 'boolean',
            'has_variant_in_stock' => 'boolean',
            'is_visible' => 'boolean',
        ];
    }

    /**
     * Only products that should appear on the public storefront.
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('is_visible', true);
    }

    /**
     * Products a shopper can find and open: visible, not switched off by hand,
     * and with at least one variant in stock (or no variants at all).
     *
     * This is the only definition of "listed". Use it wherever a storefront,
     * navigation or sitemap query decides what to show.
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeListable(Builder $query): Builder
    {
        return self::whereListable($query);
    }

    /**
     * The `listable` constraint for a builder only statically known as a bare
     * Eloquent builder, such as the one inside a `whereHas('products', ...)`
     * closure, where the scope cannot be resolved.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereListable(Builder $query): Builder
    {
        return $query->where('is_visible', true)
            ->where('in_stock', true)
            ->where('has_variant_in_stock', true);
    }

    /**
     * Whether the product can still be bought: listed on the storefront and in
     * stock. A cart line outlives these flags, so the cart and checkout ask
     * again rather than trusting what was true when it was added.
     *
     * `in_stock` is the admin's manual switch; `has_variant_in_stock` turns
     * off on its own once every variant is out of stock.
     */
    public function isPurchasable(): bool
    {
        return $this->is_visible && $this->in_stock && $this->has_variant_in_stock;
    }

    /**
     * Recompute `has_variant_in_stock` from the variants. A product with no
     * variants counts as stocked, so it behaves as it did before variants
     * tracked stock.
     */
    public function refreshVariantStock(): void
    {
        $hasVariantInStock = ! $this->variants()->exists()
            || $this->variants()->where('in_stock', true)->exists();

        if ($this->has_variant_in_stock !== $hasVariantInStock) {
            $this->has_variant_in_stock = $hasVariantInStock;
            $this->save();
        }
    }

    /**
     * Constrain the query to a single product type.
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeOfType(Builder $query, ProductType $type): Builder
    {
        return $query->where('type', $type);
    }

    /**
     * @return HasMany<Gallery, $this>
     */
    public function galleries(): HasMany
    {
        return $this->hasMany(Gallery::class)->orderBy('sort_order');
    }

    /**
     * @return HasMany<ProductVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    /**
     * The purchase-gated delivery guides for this product, in reading order.
     *
     * Never eager load this on a storefront or listing query: the relation
     * serializes with the product, and a guide is only ever meant to reach a
     * customer through an order they paid for.
     *
     * @return HasMany<ProductGuide, $this>
     */
    public function guides(): HasMany
    {
        return $this->hasMany(ProductGuide::class)->inReadingOrder();
    }

    /**
     * @return BelongsToMany<Category, $this>
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class);
    }

    /**
     * @return HasOne<PhysicalProductDetail, $this>
     */
    public function physicalDetail(): HasOne
    {
        return $this->hasOne(PhysicalProductDetail::class);
    }

    /**
     * @return HasOne<ServiceDetail, $this>
     */
    public function serviceDetail(): HasOne
    {
        return $this->hasOne(ServiceDetail::class);
    }

    /**
     * @return HasMany<ServiceEngagement, $this>
     */
    public function serviceEngagements(): HasMany
    {
        return $this->hasMany(ServiceEngagement::class);
    }

    /**
     * Guarantee the product has at least one orderable variant. A service is
     * priced only after the work is scoped (measurement → negotiation), so it
     * has no natural package; without a variant it cannot enter the cart, which
     * is keyed on a product variant. This provisions a zero-priced "Standard"
     * unit — a price-on-request placeholder mirroring the admin assign flow —
     * so the service can be ordered and its engagement negotiated later.
     */
    public function ensureOrderableVariant(): void
    {
        if ($this->variants()->exists()) {
            return;
        }

        $this->variants()->create([
            'name' => 'Standard',
            'price_npr' => 0,
            'purchase_price_npr' => 0,
        ]);
    }
}
