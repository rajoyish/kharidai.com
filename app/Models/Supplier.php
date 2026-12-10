<?php

namespace App\Models;

use App\Casts\WalletCredits;
use App\Enums\CostBasis;
use App\Enums\PriceRounding;
use App\Enums\PurchasePlatform;
use Carbon\CarbonImmutable;
use Database\Factories\SupplierFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Who a product is bought from, and the prepaid wallet held with them.
 *
 * Orders are placed on `platform`. The wallet is funded by top-ups, each of
 * which becomes a cost lot, and drawn down by purchases. Unspent credits
 * carry forward, so the wallet usually holds credits bought at several
 * different effective rates at once.
 *
 * @property int $id
 * @property string $name
 * @property PurchasePlatform $platform
 * @property string|null $contact
 * @property string|null $shop_url
 * @property string $voucher_currency
 * @property string|null $notes
 * @property string|null $telegram_bot_username
 * @property string|null $credentials
 * @property array<string, mixed>|null $scan_recipe
 * @property bool $scan_enabled
 * @property bool $is_verified Whether this supplier's scans may change variant stock without asking.
 * @property CostBasis $default_cost_basis
 * @property string $default_profit_mode
 * @property string|null $default_target_profit_npr
 * @property string|null $default_target_margin_percent
 * @property PriceRounding $default_rounding
 * @property string|null $bot_wallet_credits The wallet balance the supplier's bot last showed, from a forwarded wallet message.
 * @property CarbonImmutable|null $bot_wallet_synced_at When that balance was read.
 * @property CarbonImmutable|null $last_scanned_at
 * @property CarbonImmutable|null $next_scan_at
 * @property CarbonImmutable|null $scan_requested_at When "Scan now" asked for a scan that has not finished yet.
 * @property CarbonImmutable|null $scan_started_at When the scan in progress started, if one is running.
 * @property int|null $last_scan_seconds How long the last successful scan took, the estimate for the next one.
 * @property CarbonImmutable|null $scan_paused_until
 * @property string|null $last_scan_error_code
 * @property string|null $last_scan_error
 * @property CarbonImmutable|null $last_scan_error_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'platform', 'contact', 'shop_url', 'voucher_currency', 'notes', 'telegram_bot_username', 'credentials', 'scan_recipe', 'scan_enabled', 'is_verified', 'default_cost_basis', 'default_profit_mode', 'default_target_profit_npr', 'default_target_margin_percent', 'default_rounding'])]
#[Hidden(self::SECRET_FIELDS)]
class Supplier extends Model
{
    /** @use HasFactory<SupplierFactory> */
    use HasFactory;

    /**
     * Private details of the supplier's bot. Encrypted at rest and never
     * serialized. Admin screens only learn whether each one is set, except
     * the scan recipe, which the supplier page shows for editing.
     *
     * @var list<string>
     */
    public const SECRET_FIELDS = ['telegram_bot_username', 'credentials', 'scan_recipe'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform' => PurchasePlatform::class,
            'telegram_bot_username' => 'encrypted',
            'credentials' => 'encrypted',
            'scan_recipe' => 'encrypted:array',
            'scan_enabled' => 'boolean',
            'is_verified' => 'boolean',
            'default_cost_basis' => CostBasis::class,
            'default_target_profit_npr' => 'decimal:2',
            'default_target_margin_percent' => 'decimal:2',
            'default_rounding' => PriceRounding::class,
            'bot_wallet_credits' => WalletCredits::class,
            'bot_wallet_synced_at' => 'datetime',
            'last_scanned_at' => 'datetime',
            'next_scan_at' => 'datetime',
            'scan_requested_at' => 'datetime',
            'scan_started_at' => 'datetime',
            'last_scan_seconds' => 'integer',
            'scan_paused_until' => 'datetime',
            'last_scan_error_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<SupplierOffer, $this>
     */
    public function offers(): HasMany
    {
        return $this->hasMany(SupplierOffer::class);
    }

    /**
     * Whether the supplier's bot is set up well enough to scan.
     */
    public function isScannable(): bool
    {
        return $this->telegram_bot_username !== null && $this->scan_recipe !== null;
    }

    /**
     * @return HasMany<WalletTopUp, $this>
     */
    public function topUps(): HasMany
    {
        return $this->hasMany(WalletTopUp::class);
    }

    /**
     * @return HasOne<WalletTopUp, $this>
     */
    public function latestTopUp(): HasOne
    {
        return $this->hasOne(WalletTopUp::class)->ofMany(['topped_up_at' => 'max', 'id' => 'max']);
    }

    /**
     * @return HasMany<WalletPurchase, $this>
     */
    public function purchases(): HasMany
    {
        return $this->hasMany(WalletPurchase::class);
    }

    /**
     * @return HasMany<ProductVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    /**
     * Whether nothing has been recorded with this supplier yet, so removing
     * it erases no cost history.
     */
    public function isUnused(): bool
    {
        return ! $this->topUps()->exists() && ! $this->purchases()->exists();
    }
}
