<?php

namespace App\Services\Telegram\AdminBot;

use App\Enums\CatalogChangeSource;
use App\Models\CatalogAuditLog;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SupplierOffer;
use App\Models\User;
use App\Services\CatalogImport\GuestCopyGuard;
use App\Services\CatalogImport\PlainTextHtml;
use App\Services\Procurement\ActiveOfferSelector;
use App\Services\Procurement\PriceCalculator;
use App\Services\Procurement\SupplierPricingRule;
use App\Services\Procurement\VariantPriceHistory;
use Illuminate\Support\Str;

/**
 * What the admin bot can do to the catalog: find and view products and
 * variants, toggle stock and visibility, edit the title, short description,
 * members-only details and selling price, and review or pin supplier offers.
 *
 * Everything else is a job for the admin panel, which each view links to.
 * Every change is recorded in the catalog audit log under the admin's name.
 */
class CatalogBotActions
{
    /** Longest search result list the bot sends. */
    private const SEARCH_LIMIT = 10;

    private const PRODUCTS_PER_PAGE = 10;

    /** Longest short description, matching what imports allow. */
    public const DESCRIPTION_MAX_LENGTH = 600;

    /** Longest label on a button that shares its row with another. */
    private const BUTTON_LABEL_LENGTH = 28;

    public function __construct(
        private readonly CallbackStore $callbacks,
        private readonly ReplyPrompt $prompt,
        private readonly ActiveOfferSelector $selector,
        private readonly PriceCalculator $calculator,
        private readonly SupplierPricingRule $pricingRule,
        private readonly VariantPriceHistory $priceHistory,
        private readonly GuestCopyGuard $guestCopy,
    ) {}

    public function search(string $term): BotReply
    {
        $term = trim($term);

        if ($term === '') {
            return BotReply::text('🔎 Send <code>/find</code> followed by part of a product name.');
        }

        $products = Product::query()
            ->where('title', 'like', '%'.addcslashes($term, '%_\\').'%')
            ->orderBy('title')
            ->limit(self::SEARCH_LIMIT)
            ->get(['id', 'title', 'slug', 'is_visible', 'in_stock', 'has_variant_in_stock']);

        $footer = [$this->callbacks->button('🔎 New search', 'catalog.search'), $this->callbacks->menuButton()];

        if ($products->isEmpty()) {
            return new BotReply('🤷 No product matches <b>'.e($term).'</b>.', [$footer]);
        }

        $keyboard = Keyboard::grid($products->map(fn (Product $product): array => $this->callbacks->button(
            $this->productBadge($product).' '.Str::limit($product->title, self::BUTTON_LABEL_LENGTH),
            'product.show',
            ['id' => $product->id],
        )));
        $keyboard[] = $footer;

        $count = $products->count();

        return new BotReply(
            '🔎 <b>'.$count.' '.($count === 1 ? 'match' : 'matches').'</b> for <b>'.e($term)."</b>\n<i>🟢 live · 🔴 not for sale · 🙈 hidden</i>",
            $keyboard,
        );
    }

    public function availableProducts(int $page = 1): BotReply
    {
        $products = Product::query()->listable()
            ->orderBy('title')
            ->orderBy('id')
            ->simplePaginate(self::PRODUCTS_PER_PAGE, ['id', 'title'], page: $page);

        if ($products->isEmpty() && $page === 1) {
            return new BotReply('🛍 No products are currently available.', [[$this->callbacks->menuButton()]]);
        }

        $keyboard = Keyboard::grid($products->getCollection()->map(fn (Product $product): array => $this->callbacks->button(
            Str::limit($product->title, self::BUTTON_LABEL_LENGTH),
            'product.show',
            ['id' => $product->id],
        )));

        $navigation = [];

        if ($page > 1) {
            $navigation[] = $this->callbacks->button('◀️ Prev', 'product.index', ['page' => $page - 1]);
        }

        $navigation[] = $this->callbacks->menuButton();

        if ($products->hasMorePages()) {
            $navigation[] = $this->callbacks->button('Next ▶️', 'product.index', ['page' => $page + 1]);
        }

        $keyboard[] = $navigation;

        $title = "🛍 <b>Available products</b> · page {$page}";

        return new BotReply($products->isEmpty() ? $title."\n<i>No products on this page.</i>" : $title, $keyboard);
    }

    public function showProduct(int $id): BotReply
    {
        $product = Product::query()->with('variants')->find($id);

        if ($product === null) {
            return $this->gone('product');
        }

        $description = Str::limit($this->plainText($product->description), 400);

        $lines = [
            $this->productBadge($product).' <b>'.e($product->title).'</b>',
            '<i>'.e($product->type->label()).'</i> · '.($product->is_visible ? '👁 visible' : '🙈 hidden').' · '.($product->in_stock ? '✅ selling' : '⏸ switched off'),
            '',
            $description === '' ? '<i>No description.</i>' : '<blockquote expandable>'.e($description).'</blockquote>',
            '',
            '🏷 <b>Variants</b>',
        ];

        foreach ($product->variants as $variant) {
            $lines[] = ($variant->in_stock ? '🟢' : '🔴').' '.e($this->variantLabel($variant, $product)).' · <b>'.$this->rupees($variant->price_npr).'</b>';
        }

        if ($product->variants->isEmpty()) {
            $lines[] = '<i>None yet.</i>';
        }

        $keyboard = [
            [
                $this->callbacks->button($product->is_visible ? '🙈 Hide' : '👁 Show', 'product.toggle_visible', ['id' => $product->id], $product->is_visible ? 'Hide this product from the storefront?' : 'Show this product on the storefront?'),
                $this->callbacks->button($product->in_stock ? '⏸ Switch off' : '▶️ Switch on', 'product.toggle_stock', ['id' => $product->id], $product->in_stock ? 'Switch this product off as out of stock?' : 'Switch this product back on?'),
            ],
            [
                $this->callbacks->button('✏️ Title', 'product.edit', ['id' => $product->id, 'field' => 'title']),
                $this->callbacks->button('📝 Description', 'product.edit', ['id' => $product->id, 'field' => 'description']),
                $this->callbacks->button('🔒 Members', 'product.edit', ['id' => $product->id, 'field' => 'hidden_description']),
            ],
            ...Keyboard::grid($product->variants->map(fn (ProductVariant $variant): array => $this->callbacks->button(
                ($variant->in_stock ? '🟢 ' : '🔴 ').Str::limit($this->variantLabel($variant, $product), self::BUTTON_LABEL_LENGTH),
                'variant.show',
                ['id' => $variant->id],
            ))),
            [
                $this->callbacks->button('◀️ Products', 'product.index'),
                $this->callbacks->menuButton(),
                Keyboard::link('🌐 Admin', route('admin.products.edit', $product)),
            ],
        ];

        return new BotReply(implode("\n", $lines), $keyboard);
    }

    public function showVariant(int $id): BotReply
    {
        $variant = ProductVariant::query()->with(['product', 'supplier'])->withCount('supplierOffers')->find($id);

        if ($variant === null) {
            return $this->gone('variant');
        }

        $offerCount = (int) $variant->getAttribute('supplier_offers_count');

        $lines = [
            ($variant->in_stock ? '🟢' : '🔴').' <b>'.e($variant->name).'</b>',
            '<i>'.e($variant->product->title).'</i>',
            '',
            '💰 <b>'.$this->rupees($variant->price_npr).'</b> · '.($variant->in_stock ? 'in stock' : 'out of stock'),
            '🏭 '.($variant->supplier ? e($variant->supplier->name).' · '.$this->credits($variant->supplier_cost_credits).' credits' : '<i>No supplier</i>'),
            '🧾 '.$offerCount.' supplier '.($offerCount === 1 ? 'offer' : 'offers'),
        ];

        $keyboard = [
            [Keyboard::style($this->callbacks->button(
                $variant->in_stock ? '🔴 Mark out of stock' : '🟢 Restock',
                'variant.toggle_stock',
                ['id' => $variant->id],
                $variant->in_stock ? 'Mark this variant out of stock?' : 'Mark this variant in stock?',
            ), $variant->in_stock ? 'danger' : 'success')],
            [
                $this->callbacks->button('🧮 Quote', 'variant.quote', ['id' => $variant->id]),
                $this->callbacks->button('💰 Set price', 'variant.edit', ['id' => $variant->id, 'field' => 'price_npr']),
            ],
            [
                $this->callbacks->button('🔒 Members', 'variant.edit', ['id' => $variant->id, 'field' => 'hidden_description']),
                $this->callbacks->button("🧾 Offers ({$offerCount})", 'variant.offers', ['id' => $variant->id]),
            ],
            [
                $this->callbacks->button('◀️ Product', 'product.show', ['id' => $variant->product_id]),
                $this->callbacks->menuButton(),
                Keyboard::link('🌐 Admin', route('admin.products.variants.pricing.show', ['product' => $variant->product, 'variant' => $variant])),
            ],
        ];

        return new BotReply(implode("\n", $lines), $keyboard);
    }

    public function toggleProduct(int $id, string $field, User $admin): BotReply
    {
        $product = Product::query()->find($id);

        if ($product === null) {
            return $this->gone('product');
        }

        $before = [$field => $product->{$field}];
        $product->update([$field => ! $product->{$field}]);
        CatalogAuditLog::record($product, 'product_'.$field.'_toggled', CatalogChangeSource::TelegramBot, $admin, $before, [$field => $product->{$field}]);

        return $this->showProduct($product->id);
    }

    public function toggleVariantStock(int $id, User $admin): BotReply
    {
        $variant = ProductVariant::query()->find($id);

        if ($variant === null) {
            return $this->gone('variant');
        }

        $before = ['in_stock' => $variant->in_stock];
        $variant->update(['in_stock' => ! $variant->in_stock]);
        CatalogAuditLog::record($variant, $variant->in_stock ? 'variant_restocked' : 'variant_marked_out_of_stock', CatalogChangeSource::TelegramBot, $admin, $before, ['in_stock' => $variant->in_stock]);

        return $this->showVariant($variant->id);
    }

    /**
     * Ask the admin to type a new value for a field.
     */
    public function promptEdit(string $model, int $id, string $field): BotReply
    {
        $labels = [
            'title' => 'the new title',
            'description' => 'the new short description: one paragraph, up to '.self::DESCRIPTION_MAX_LENGTH.' characters, about what the product is and does. Guests see it, so leave delivery, activation, sources, warranty and discounts to the members-only details',
            'hidden_description' => 'the new members-only details. Separate paragraphs with a blank line',
            'price_npr' => 'the new selling price in rupees, like 1499',
        ];

        if (! isset($labels[$field])) {
            return BotReply::text('🚫 That field cannot be edited here.');
        }

        $this->prompt->await($model.'.typed', ['id' => $id, 'field' => $field]);

        return new BotReply('✏️ Send '.$labels[$field].".\n<i>Send /cancel to stop.</i>", forceReply: true);
    }

    /**
     * Check a typed value and ask the admin to confirm it before saving.
     *
     * @param  array<string, mixed>  $payload
     */
    public function previewTyped(string $model, array $payload, string $value): BotReply
    {
        $value = trim($value);
        $field = (string) $payload['field'];
        $error = $this->validationError($field, $value);

        if ($error !== null) {
            $this->prompt->await($model.'.typed', $payload);

            return new BotReply('⚠️ '.e($error)."\n<i>Try again, or send /cancel.</i>", forceReply: true);
        }

        $shown = $field === 'price_npr' ? '<b>'.$this->rupees((float) $value).'</b>' : '<blockquote expandable>'.e(Str::limit($value, 1500)).'</blockquote>';

        return new BotReply("👀 <b>New {$this->fieldLabel($field)}</b>\n\n{$shown}", [[
            Keyboard::style($this->callbacks->button('💾 Save', $model.'.save', [...$payload, 'value' => $value]), 'success'),
            $this->callbacks->button('✖️ Cancel', $model.'.show', ['id' => $payload['id']]),
        ]]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function saveTyped(string $model, array $payload, User $admin): BotReply
    {
        $id = (int) $payload['id'];
        $record = $model === 'product' ? Product::query()->find($id) : ProductVariant::query()->find($id);

        if ($record === null) {
            return $this->gone($model);
        }

        $field = (string) $payload['field'];
        $value = (string) $payload['value'];
        $allowed = $model === 'product' ? ['title', 'description', 'hidden_description'] : ['hidden_description', 'price_npr'];

        if (! in_array($field, $allowed, true) || $this->validationError($field, $value) !== null) {
            return BotReply::text('⚠️ That value can no longer be saved.');
        }

        $before = [$field => $record->getAttribute($field)];
        $record->update([$field => match ($field) {
            'title' => $value,
            'price_npr' => round((float) $value, 2),
            default => PlainTextHtml::from($value),
        }]);

        if ($record instanceof ProductVariant && $field === 'price_npr') {
            $this->priceHistory->recordManualChange($record, $admin);
        }

        CatalogAuditLog::record($record, $model.'_'.$field.'_edited', CatalogChangeSource::TelegramBot, $admin, $before, [$field => $record->getAttribute($field)]);

        return $record instanceof Product ? $this->showProduct($record->id) : $this->showVariant($record->id);
    }

    /**
     * A fresh price quote for the variant's current supplier and credit
     * cost, using the supplier's default pricing rule.
     */
    public function quote(int $id): BotReply
    {
        $variant = ProductVariant::query()->with('supplier')->find($id);

        if ($variant === null) {
            return $this->gone('variant');
        }

        if ($variant->supplier === null || $variant->supplier_cost_credits === null) {
            return new BotReply('🧮 This variant has no supplier or credit cost yet, so it cannot be quoted.', [$this->backToVariant($variant)]);
        }

        $input = $this->pricingRule->quoteInput($variant->supplier, $variant->supplier_cost_credits);
        $quote = $this->calculator->quote($input);

        if ($quote['selling_price_npr'] === null) {
            return new BotReply('🧮 '.e($variant->supplier->name).' has no top-ups yet, so there is no credit price to quote from. Add a top-up in the admin panel.', [$this->backToVariant($variant)]);
        }

        $lines = [
            '🧮 <b>Quote</b> · '.e($variant->name),
            '',
            '💸 Cost: '.$this->credits($variant->supplier_cost_credits).' credits ≈ '.$this->rupees((float) $quote['total_cost_npr']),
            '💡 Suggested: <b>'.$this->rupees((float) $quote['selling_price_npr']).'</b> · profit '.$this->rupees((float) $quote['profit_npr']),
            '🏷 Current: '.$this->rupees($variant->price_npr),
        ];

        foreach ($quote['warnings'] as $warning) {
            $lines[] = '⚠️ '.e($warning);
        }

        return new BotReply(implode("\n", $lines), [[
            Keyboard::style($this->callbacks->button('✅ Apply '.$this->rupees((float) $quote['selling_price_npr']), 'variant.apply_quote', ['id' => $variant->id, 'input' => $input]), 'success'),
            $this->callbacks->button('✖️ Keep current', 'variant.show', ['id' => $variant->id]),
        ]]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function applyQuote(int $id, array $input, User $admin): BotReply
    {
        $variant = ProductVariant::query()->find($id);

        if ($variant === null) {
            return $this->gone('variant');
        }

        $before = ['price_npr' => $variant->price_npr];
        $applied = $this->priceHistory->applyQuote($variant, $input, true, $admin);

        if ($applied === null) {
            return BotReply::text('⚠️ The quote can no longer be applied: the supplier has no credit price. Add a top-up first.');
        }

        CatalogAuditLog::record($variant, 'variant_price_applied', CatalogChangeSource::TelegramBot, $admin, $before, ['price_npr' => $variant->price_npr]);

        return $this->showVariant($variant->id);
    }

    public function offers(int $id): BotReply
    {
        $variant = ProductVariant::query()->find($id);

        if ($variant === null) {
            return $this->gone('variant');
        }

        $offers = $variant->supplierOffers()->with('supplier:id,name')->orderBy('cost_credits')->orderBy('id')->get();

        if ($offers->isEmpty()) {
            return new BotReply('🧾 No supplier offers for <b>'.e($variant->name).'</b> yet.', [$this->backToVariant($variant)]);
        }

        $lines = ['🧾 <b>Offers</b> · '.e($variant->name), '<i>The cheapest in stock wins unless one is pinned.</i>', ''];
        $pinButtons = [];

        foreach ($offers as $offer) {
            $isPinned = $offer->id === $variant->pinned_supplier_offer_id;
            $lines[] = ($offer->in_stock ? '🟢' : '🔴').' '.e($offer->supplier->name).' · <b>'.$this->credits($offer->cost_credits).'</b> credits'
                .($isPinned ? ' 📌' : '').($offer->supplier_id === $variant->supplier_id ? ' · 🛒 buying' : '');

            if (! $isPinned) {
                $pinButtons[] = $this->callbacks->button('📌 '.Str::limit($offer->supplier->name, self::BUTTON_LABEL_LENGTH), 'variant.pin', ['id' => $variant->id, 'offer_id' => $offer->id], 'Always buy this variant from '.$offer->supplier->name.'?');
            }
        }

        $keyboard = Keyboard::grid($pinButtons);

        if ($variant->pinned_supplier_offer_id !== null) {
            $keyboard[] = [$this->callbacks->button('📍 Unpin', 'variant.unpin', ['id' => $variant->id], 'Go back to the cheapest offer in stock?')];
        }

        $keyboard[] = $this->backToVariant($variant);

        return new BotReply(implode("\n", $lines), $keyboard);
    }

    public function pin(int $id, ?int $offerId, User $admin): BotReply
    {
        $variant = ProductVariant::query()->find($id);

        if ($variant === null) {
            return $this->gone('variant');
        }

        if ($offerId !== null && ! SupplierOffer::query()->whereKey($offerId)->where('product_variant_id', $variant->id)->exists()) {
            return BotReply::text('🤷 That offer no longer belongs to this variant.');
        }

        $before = ['pinned_supplier_offer_id' => $variant->pinned_supplier_offer_id];
        $variant->forceFill(['pinned_supplier_offer_id' => $offerId])->save();
        CatalogAuditLog::record($variant, $offerId === null ? 'offer_unpinned' : 'offer_pinned', CatalogChangeSource::TelegramBot, $admin, $before, ['pinned_supplier_offer_id' => $offerId]);
        $this->selector->reselect($variant, CatalogChangeSource::TelegramBot, $admin);

        return $this->offers($variant->id);
    }

    private function validationError(string $field, string $value): ?string
    {
        return match ($field) {
            'title' => $value === '' || mb_strlen($value) > 255 ? 'A title needs 1 to 255 characters.' : null,
            'description' => match (true) {
                $value === '' => 'The description cannot be empty.',
                ! $this->guestCopy->isOneParagraph($value) => 'Keep the description to one paragraph. Put the rest in the members-only details.',
                mb_strlen($value) > self::DESCRIPTION_MAX_LENGTH => 'Keep the description under '.self::DESCRIPTION_MAX_LENGTH.' characters.',
                default => $this->guestCopy->message($value, 'The description'),
            },
            'hidden_description' => $value === '' || mb_strlen($value) > 20000 ? 'The details need 1 to 20,000 characters.' : null,
            'price_npr' => ! is_numeric($value) || (float) $value < 0 || (float) $value > 99999999 ? 'Send a price in rupees, like 1499.' : null,
            default => 'That field cannot be edited here.',
        };
    }

    private function fieldLabel(string $field): string
    {
        return match ($field) {
            'title' => 'title',
            'description' => 'description',
            'hidden_description' => 'members-only details',
            'price_npr' => 'selling price',
            default => $field,
        };
    }

    private function productBadge(Product $product): string
    {
        return match (true) {
            ! $product->is_visible => '🙈',
            ! $product->isPurchasable() => '🔴',
            default => '🟢',
        };
    }

    /**
     * A variant's name without the product title it often repeats, so
     * "Netflix - 1 Month" reads "1 Month" under Netflix.
     */
    private function variantLabel(ProductVariant $variant, Product $product): string
    {
        $prefix = '/^'.preg_quote($product->title, '/').'\s*[-–—:·|]?\s*/iu';
        $short = trim((string) preg_replace($prefix, '', $variant->name));

        return $short === '' ? $variant->name : $short;
    }

    private function gone(string $model): BotReply
    {
        return new BotReply("🤷 That {$model} no longer exists.", [[$this->callbacks->menuButton()]]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function backToVariant(ProductVariant $variant): array
    {
        return [$this->callbacks->button('◀️ Variant', 'variant.show', ['id' => $variant->id]), $this->callbacks->menuButton()];
    }

    /**
     * A price in rupees, without paisa when it is a whole number.
     */
    private function rupees(float $amount): string
    {
        return 'Rs. '.number_format($amount, fmod($amount, 1.0) === 0.0 ? 0 : 2);
    }

    private function plainText(?string $html): string
    {
        $spaced = preg_replace('/<\/(p|li|h[1-6]|div|blockquote)>|<br\s*\/?>/i', ' ', (string) $html) ?? '';

        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($spaced))) ?? '');
    }

    private function credits(?string $credits): string
    {
        return $credits === null ? '—' : rtrim(rtrim($credits, '0'), '.');
    }
}
