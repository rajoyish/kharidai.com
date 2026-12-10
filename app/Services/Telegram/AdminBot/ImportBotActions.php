<?php

namespace App\Services\Telegram\AdminBot;

use App\Enums\CostBasis;
use App\Enums\ImportBatchStatus;
use App\Enums\ImportItemDecision;
use App\Enums\ImportItemKind;
use App\Enums\ImportItemStatus;
use App\Enums\ProductType;
use App\Models\ImportBatch;
use App\Models\ImportBatchItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\CatalogImport\ApplyImportBatch;
use App\Services\CatalogImport\GuestCopyGuard;
use App\Services\Procurement\PriceCalculator;
use App\Services\Procurement\SupplierPricingRule;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Import batches in the admin bot: list and summarise them, walk through
 * their items one by one, decide what each becomes, edit the proposed
 * listing of a new item, and approve or reject.
 *
 * Decisions follow the same rules as the admin panel (see
 * ImportBatchItem::allowedDecisions). Editing an item changes only its
 * proposal: the catalog changes when the item is applied.
 */
class ImportBotActions
{
    private const ITEMS_PER_PAGE = 8;

    private const ITEM_BUTTONS_PER_ROW = 4;

    private const PICKER_LIMIT = 8;

    /** The proposal fields the admin can retype, with what the prompt asks for. */
    private const EDITABLE_FIELDS = [
        'product_title' => 'the product title',
        'description' => 'the short product description: one paragraph, up to '.CatalogBotActions::DESCRIPTION_MAX_LENGTH.' characters, about what the product is and does. Guests see it, so leave delivery, activation, sources, warranty and discounts to the members-only terms',
        'variant_name' => 'the variant name, like 1 Month',
        'credit_rate' => 'the rupees one supplier credit costs, like 140. Send 0 to use the supplier\'s own rate',
    ];

    public function __construct(
        private readonly CallbackStore $callbacks,
        private readonly ReplyPrompt $prompt,
        private readonly ApplyImportBatch $applier,
        private readonly PriceCalculator $calculator,
        private readonly SupplierPricingRule $pricingRule,
        private readonly GuestCopyGuard $guestCopy,
    ) {}

    public function pendingBatches(): BotReply
    {
        $batches = ImportBatch::query()
            ->with('supplier:id,name')
            ->withCount(['items as pending_items_count' => fn ($query) => $query->where('status', ImportItemStatus::Pending)])
            ->where('status', ImportBatchStatus::Pending)
            ->latest('id')
            ->limit(10)
            ->get();

        if ($batches->isEmpty()) {
            return new BotReply('✨ No import batches are waiting for review.', [[$this->callbacks->menuButton()]]);
        }

        $keyboard = array_values($batches->map(fn (ImportBatch $batch): array => [
            $this->callbacks->button(
                '📦 #'.$batch->id.' '.Str::limit($batch->supplier->name, 30).' · '.$batch->getAttribute('pending_items_count').' items',
                'batch.show',
                ['id' => $batch->id],
            ),
        ])->all());
        $keyboard[] = [$this->callbacks->menuButton()];

        return new BotReply('📥 <b>Import batches</b> · '.$batches->count().' waiting for review', $keyboard);
    }

    /**
     * The batch summary with one button per waiting item, a page at a time.
     */
    public function show(int $id, int $page = 1): BotReply
    {
        $batch = ImportBatch::query()->with(['supplier:id,name', 'items' => fn ($query) => $query->orderBy('id')])->find($id);

        if ($batch === null) {
            return new BotReply('🤷 That batch no longer exists.', [[$this->callbacks->menuButton()]]);
        }

        $pending = $batch->items->filter(fn (ImportBatchItem $item): bool => $item->isPending())->values();
        $byKind = $pending->countBy(fn (ImportBatchItem $item): string => $item->kind->value);
        $decided = $pending->filter(fn (ImportBatchItem $item): bool => $item->decision !== null)->count();

        $lines = [
            '📦 <b>Batch #'.$batch->id.'</b> · '.e($batch->supplier->name),
            '<i>'.e($batch->source->label()).' · '.e($batch->status->label()).'</i>',
            '',
            '🆕 '.($byKind[ImportItemKind::New->value] ?? 0).' new · ✏️ '.($byKind[ImportItemKind::Changed->value] ?? 0).' changed · 👻 '.($byKind[ImportItemKind::Missing->value] ?? 0).' gone',
        ];

        if ($pending->isNotEmpty()) {
            $lines[] = '✅ '.$decided.' decided · ⚪ '.($pending->count() - $decided).' to decide';
            $lines[] = '';
            $lines[] = '<i>Tap an item\'s number to edit it and choose what it becomes.</i>';
        }

        $pages = max(1, (int) ceil($pending->count() / self::ITEMS_PER_PAGE));
        $page = min(max(1, $page), $pages);

        // Telegram centres button labels, so the names go in the message,
        // where they read left-aligned, and the buttons carry only numbers.
        $onPage = $pending->forPage($page, self::ITEMS_PER_PAGE);

        if ($onPage->isNotEmpty()) {
            $lines[] = '';

            foreach ($onPage as $index => $item) {
                $lines[] = '<b>'.($index + 1).'.</b> '.$this->decisionIcon($item).' '.e(Str::limit((string) $item->payload['name'], 60)).' · '.$this->credits($item->payload['cost_credits']).' cr';
            }
        }

        $keyboard = $onPage
            ->map(fn (ImportBatchItem $item, int $index): array => $this->callbacks->button(
                $this->decisionIcon($item).' '.($index + 1),
                'item.show',
                ['id' => $item->id],
            ))
            ->values()
            ->chunk(self::ITEM_BUTTONS_PER_ROW)
            ->map(fn ($row): array => $row->values()->all())
            ->all();

        if ($pages > 1) {
            $keyboard[] = array_values(array_filter([
                $page > 1 ? $this->callbacks->button('◀️ Prev', 'batch.show', ['id' => $batch->id, 'page' => $page - 1]) : null,
                $this->callbacks->button("📄 {$page}/{$pages}", 'batch.show', ['id' => $batch->id, 'page' => $page]),
                $page < $pages ? $this->callbacks->button('Next ▶️', 'batch.show', ['id' => $batch->id, 'page' => $page + 1]) : null,
            ]));
        }

        if ($batch->isPending()) {
            $keyboard[] = [
                Keyboard::style($this->callbacks->button("✅ Apply decided ({$decided})", 'batch.approve', ['id' => $batch->id], 'Apply every decided item in batch #'.$batch->id.'?'), 'success'),
                Keyboard::style($this->callbacks->button('🗑 Reject', 'batch.reject', ['id' => $batch->id], 'Reject batch #'.$batch->id.' without changing the catalog?'), 'danger'),
            ];
        }

        $keyboard[] = $this->footer($batch);

        return new BotReply(implode("\n", $lines), $keyboard);
    }

    /**
     * One item: what the supplier lists, the proposed listing, its price and
     * the decision, with buttons to change any of them.
     */
    public function showItem(int $id, ?string $notice = null): BotReply
    {
        $item = ImportBatchItem::query()->with('batch.supplier')->find($id);

        if ($item === null) {
            return new BotReply('🤷 That item no longer exists.', [[$this->callbacks->menuButton()]]);
        }

        $batch = $item->batch;
        $isNew = $item->kind === ImportItemKind::New;
        $payload = $item->payload;
        $siblings = $batch->items()->where('status', ImportItemStatus::Pending)->orderBy('id')->pluck('id');
        $position = $siblings->search($item->id);

        $lines = array_values(array_filter([
            $notice,
            $this->kindIcon($item->kind).' <b>'.e((string) $payload['name']).'</b>',
            '<i>'.e($batch->supplier->name).' · '.$this->credits($payload['cost_credits']).' credits · '.($item->isSoldOut() ? '🔴 sold out' : '🟢 in stock')
                .($position !== false ? ' · item '.($position + 1).' of '.$siblings->count() : '').'</i>',
        ], fn (?string $line): bool => $line !== null));

        $lines[] = '';

        if ($isNew) {
            $product = $payload['product'] ?? [];
            $description = trim((string) ($product['description'] ?? ''));
            $lines[] = '📦 <b>'.e((string) ($product['title'] ?? $payload['name'])).'</b> · <i>'.e((ProductType::tryFrom((string) ($product['type'] ?? '')) ?? ProductType::Digital)->label()).'</i>';
            $lines[] = '🏷 '.e((string) ($payload['variant']['name'] ?? $payload['name']));
            $lines[] = $description === '' ? '📝 <i>No description yet.</i>' : '<blockquote expandable>'.e(Str::limit($description, 600)).'</blockquote>';
            $lines[] = $this->priceLine($item);
        } else {
            foreach ($this->changes($item) as $change) {
                $lines[] = $change;
            }
        }

        $lines[] = '';
        $lines[] = '🎯 '.$this->decisionSummary($item);

        if ($item->error !== null) {
            $lines[] = '⚠️ '.e($item->error);
        }

        $editable = $batch->isPending() && $item->isPending();
        $keyboard = [];

        if ($editable) {
            $keyboard = Keyboard::grid(array_map(
                fn (ImportItemDecision $decision): array => $this->decisionButton($item, $decision),
                $item->allowedDecisions(),
            ));

            if ($isNew) {
                $keyboard[] = [
                    $this->callbacks->button('✏️ Title', 'item.edit', ['id' => $item->id, 'field' => 'product_title']),
                    $this->callbacks->button('🏷 Variant', 'item.edit', ['id' => $item->id, 'field' => 'variant_name']),
                ];
                $keyboard[] = [
                    $this->callbacks->button('📝 Description', 'item.edit', ['id' => $item->id, 'field' => 'description']),
                    $this->callbacks->button('💱 Credit rate', 'item.edit', ['id' => $item->id, 'field' => 'credit_rate']),
                ];
            }

            if ($item->decision !== null) {
                $keyboard[] = [Keyboard::style($this->callbacks->button('🚀 Apply this item', 'item.apply', ['id' => $item->id], 'Apply "'.Str::limit((string) $payload['name'], 60).'" to the catalog now?'), 'primary')];
            }
        }

        $navigation = [];

        if ($position !== false && $position > 0) {
            $navigation[] = $this->callbacks->button('◀️ Prev', 'item.show', ['id' => $siblings[$position - 1]]);
        }

        $navigation[] = $this->callbacks->button('📦 Batch', 'batch.show', ['id' => $batch->id, 'page' => $position === false ? 1 : intdiv($position, self::ITEMS_PER_PAGE) + 1]);

        if ($position !== false && $position < $siblings->count() - 1) {
            $navigation[] = $this->callbacks->button('Next ▶️', 'item.show', ['id' => $siblings[$position + 1]]);
        } elseif ($position === false && $siblings->isNotEmpty()) {
            $navigation[] = $this->callbacks->button('Next ▶️', 'item.show', ['id' => $siblings->first()]);
        }

        $keyboard[] = $navigation;

        return new BotReply(implode("\n", $lines), $keyboard);
    }

    /**
     * Record a decision that needs no target, or the target picked for one
     * that does.
     */
    public function decide(int $id, string $decision, ?int $targetId = null): BotReply
    {
        $item = $this->editableItem($id);
        $choice = ImportItemDecision::tryFrom($decision);

        if (! $item instanceof ImportBatchItem) {
            return $item;
        }

        if ($choice === null || ! in_array($choice, $item->allowedDecisions(), true)) {
            return $this->showItem($id, '⚠️ That choice does not apply to this item.');
        }

        if ($choice === ImportItemDecision::Link && ! ProductVariant::query()->whereKey($targetId)->exists()) {
            return $this->picker($id, $choice->value);
        }

        if ($choice === ImportItemDecision::NewVariant && ! Product::query()->whereKey($targetId)->exists()) {
            return $this->picker($id, $choice->value);
        }

        $item->update([
            'decision' => $choice,
            'target_variant_id' => $choice === ImportItemDecision::Link ? $targetId : ($item->kind === ImportItemKind::New ? null : $item->target_variant_id),
            'target_product_id' => $choice === ImportItemDecision::NewVariant ? $targetId : null,
            'error' => null,
        ]);

        return $this->showItem($id, '✅ Set to <b>'.e($choice->label()).'</b>.');
    }

    /**
     * Choices for a decision that needs a target: the suggested variants or
     * their products, or what matches a typed search.
     */
    public function picker(int $id, string $decision, ?string $term = null): BotReply
    {
        $item = $this->editableItem($id);

        if (! $item instanceof ImportBatchItem) {
            return $item;
        }

        $isLink = $decision === ImportItemDecision::Link->value;
        $term = $term === null ? null : trim($term);
        $like = $term === null ? null : '%'.addcslashes($term, '%_\\').'%';

        $variants = ProductVariant::query()
            ->with('product:id,title')
            ->when($like === null, fn ($query) => $query->whereKey($item->suggested_variant_ids ?? []))
            ->when($like !== null, fn ($query) => $query->where(fn ($query) => $query
                ->where('name', 'like', $like)
                ->orWhereHas('product', fn ($query) => $query->where('title', 'like', $like))))
            ->orderBy('product_id')
            ->limit(self::PICKER_LIMIT * 3)
            ->get(['id', 'product_id', 'name']);

        $choices = $isLink
            ? $variants->take(self::PICKER_LIMIT)->map(fn (ProductVariant $variant): array => $this->callbacks->button(
                '🔗 '.Str::limit($variant->product->title.' · '.$variant->name, 50),
                'item.decide',
                ['id' => $item->id, 'decision' => $decision, 'target' => $variant->id],
            ))
            : $this->productChoices($variants, $like)->map(fn (Product $product): array => $this->callbacks->button(
                '➕ '.Str::limit($product->title, 50),
                'item.decide',
                ['id' => $item->id, 'decision' => $decision, 'target' => $product->id],
            ));

        $what = $isLink ? 'the variant to link to' : 'the product to add the variant to';
        $heading = $term === null
            ? ($choices->isEmpty() ? '🤷 No suggestions. Search for '.$what.'.' : '💡 Suggested · pick '.$what.':')
            : ($choices->isEmpty() ? '🤷 Nothing matches <b>'.e($term).'</b>.' : '🔎 Matches for <b>'.e($term).'</b> · pick '.$what.':');

        $keyboard = $choices->map(fn (array $button): array => [$button])->values()->all();
        $keyboard[] = [
            $this->callbacks->button('🔎 Search', 'item.search', ['id' => $item->id, 'decision' => $decision]),
            $this->callbacks->button('◀️ Item', 'item.show', ['id' => $item->id]),
        ];

        return new BotReply('<b>'.e((string) $item->payload['name'])."</b>\n".$heading, $keyboard);
    }

    public function promptSearch(int $id, string $decision): BotReply
    {
        $this->prompt->await('item.search', ['id' => $id, 'decision' => $decision]);

        return new BotReply("🔎 Send part of a product or variant name.\n<i>Send /cancel to stop.</i>", forceReply: true);
    }

    public function promptEdit(int $id, string $field): BotReply
    {
        if (! isset(self::EDITABLE_FIELDS[$field])) {
            return BotReply::text('🚫 That field cannot be edited here.');
        }

        $this->prompt->await('item.typed', ['id' => $id, 'field' => $field]);

        return new BotReply('✏️ Send '.self::EDITABLE_FIELDS[$field].".\n<i>Send /cancel to stop.</i>", forceReply: true);
    }

    /**
     * Save a typed value into the item's proposal.
     *
     * @param  array<string, mixed>  $prompt
     */
    public function saveTyped(array $prompt, string $value): BotReply
    {
        $id = (int) ($prompt['id'] ?? 0);
        $field = (string) ($prompt['field'] ?? '');
        $value = trim($value);
        $item = $this->editableItem($id);

        if (! $item instanceof ImportBatchItem) {
            return $item;
        }

        if ($item->kind !== ImportItemKind::New || ! isset(self::EDITABLE_FIELDS[$field])) {
            return $this->showItem($id, '🚫 That field cannot be edited here.');
        }

        $error = $this->validationError($field, $value);

        if ($error !== null) {
            $this->prompt->await('item.typed', $prompt);

            return new BotReply('⚠️ '.e($error)."\n<i>Try again, or send /cancel.</i>", forceReply: true);
        }

        if ($field === 'credit_rate') {
            $item->update(['pricing_override' => (float) $value > 0
                ? ['cost_basis' => CostBasis::Manual->value, 'manual_npr_per_credit' => (string) $value]
                : null]);

            return $this->showItem($id, '💾 Credit rate saved.');
        }

        $payload = $item->payload;

        match ($field) {
            'product_title' => $payload['product']['title'] = $value,
            'description' => $payload['product']['description'] = $value,
            'variant_name' => $payload['variant']['name'] = $value,
        };

        $item->update(['payload' => $payload, 'error' => null]);

        return $this->showItem($id, '💾 Saved.');
    }

    /**
     * Apply one decided item now.
     */
    public function applyItem(int $id, User $admin): BotReply
    {
        $item = $this->editableItem($id);

        if (! $item instanceof ImportBatchItem) {
            return $item;
        }

        $counts = $this->applier->apply($item->batch, $admin, [$item->id]);

        return $this->showItem($id, match (true) {
            $counts['applied'] > 0 => '🚀 Applied to the catalog.',
            $counts['skipped'] > 0 => '⏭ Skipped. The catalog is unchanged.',
            $counts['undecided'] > 0 => '⚠️ Choose what to do with this item first.',
            default => '❌ Could not apply this item.',
        });
    }

    public function approve(int $id, User $admin): BotReply
    {
        $batch = ImportBatch::query()->find($id);

        if ($batch === null || ! $batch->isPending()) {
            return $this->notPending();
        }

        $counts = $this->applier->apply($batch, $admin);

        $summary = "Batch #{$batch->id}: {$counts['applied']} applied, {$counts['skipped']} skipped";
        $summary .= $counts['failed'] > 0 ? ", {$counts['failed']} failed (open the items to see why)" : '';
        $summary .= $counts['undecided'] > 0 ? ", {$counts['undecided']} still need a decision" : '';

        return new BotReply('✅ '.e($summary).'.', [
            [$this->callbacks->button('📦 Open batch', 'batch.show', ['id' => $batch->id])],
            $this->footer($batch),
        ]);
    }

    public function reject(int $id, User $admin): BotReply
    {
        $batch = ImportBatch::query()->find($id);

        if ($batch === null || ! $batch->isPending()) {
            return $this->notPending();
        }

        $this->applier->reject($batch, $admin);

        return new BotReply("🗑 Batch #{$batch->id} rejected. Nothing in the catalog changed.", [$this->footer($batch)]);
    }

    /**
     * The item when it can still be changed, or the reply saying why not.
     */
    private function editableItem(int $id): ImportBatchItem|BotReply
    {
        $item = ImportBatchItem::query()->with('batch.supplier')->find($id);

        if ($item === null) {
            return new BotReply('🤷 That item no longer exists.', [[$this->callbacks->menuButton()]]);
        }

        if (! $item->batch->isPending() || ! $item->isPending()) {
            return $this->showItem($id, '👌 This item is no longer waiting for review.');
        }

        return $item;
    }

    /**
     * Products to add a variant to: those of the suggested or matching
     * variants, then products whose title matches the search.
     *
     * @param  Collection<int, ProductVariant>  $variants
     * @return Collection<int, Product>
     */
    private function productChoices(Collection $variants, ?string $like): Collection
    {
        $products = $variants->pluck('product')->filter()->unique('id');

        if ($like !== null) {
            $products = $products->concat(Product::query()->where('title', 'like', $like)->orderBy('title')->limit(self::PICKER_LIMIT)->get(['id', 'title']))
                ->unique('id');
        }

        return $products->take(self::PICKER_LIMIT)->values();
    }

    /**
     * @return array<string, mixed>
     */
    private function decisionButton(ImportBatchItem $item, ImportItemDecision $decision): array
    {
        $isChosen = $item->decision === $decision;
        $label = match ($decision) {
            ImportItemDecision::Apply => '✔️ Apply change',
            ImportItemDecision::NewProduct => '✨ New product',
            ImportItemDecision::NewVariant => '➕ Add to product',
            ImportItemDecision::Link => '🔗 Link variant',
            ImportItemDecision::Skip => '⏭ Skip',
        };

        $needsTarget = in_array($decision, [ImportItemDecision::Link, ImportItemDecision::NewVariant], true);
        $button = $needsTarget
            ? $this->callbacks->button($label, 'item.pick', ['id' => $item->id, 'decision' => $decision->value])
            : $this->callbacks->button($label, 'item.decide', ['id' => $item->id, 'decision' => $decision->value]);

        return $isChosen ? Keyboard::style($button, 'success') : $button;
    }

    private function decisionSummary(ImportBatchItem $item): string
    {
        return match ($item->decision) {
            null => '<i>Not decided yet</i>',
            ImportItemDecision::Link => '🔗 Link to <b>'.e($this->variantLabel($item->target_variant_id)).'</b>',
            ImportItemDecision::NewVariant => '➕ New variant on <b>'.e((string) Product::query()->whereKey($item->target_product_id)->value('title')).'</b>',
            ImportItemDecision::NewProduct => '✨ Create a hidden new product',
            ImportItemDecision::Skip => '⏭ Skip this item',
            ImportItemDecision::Apply => '✔️ Apply the change',
        }.($item->isPending() ? '' : ' · <b>'.e(ucfirst($item->status->value)).'</b>');
    }

    private function variantLabel(?int $variantId): string
    {
        $variant = ProductVariant::query()->with('product:id,title')->find($variantId);

        return $variant === null ? 'a deleted variant' : $variant->product->title.' · '.$variant->name;
    }

    /**
     * What a changed or disappeared item changes on the linked offer.
     *
     * @return list<string>
     */
    private function changes(ImportBatchItem $item): array
    {
        $previous = $item->payload['previous'] ?? [];
        $lines = ['🔗 '.e($this->variantLabel($item->target_variant_id))];

        if (array_key_exists('name', $previous) && $previous['name'] !== $item->payload['name']) {
            $lines[] = '✏️ Name: '.e((string) $previous['name']).' → '.e((string) $item->payload['name']);
        }

        if (array_key_exists('cost_credits', $previous) && $this->credits($previous['cost_credits']) !== $this->credits($item->payload['cost_credits'])) {
            $lines[] = '💸 Cost: '.$this->credits($previous['cost_credits']).' → <b>'.$this->credits($item->payload['cost_credits']).'</b> credits';
        }

        if (array_key_exists('in_stock', $previous) && (bool) $previous['in_stock'] !== (bool) $item->payload['in_stock']) {
            $lines[] = (bool) $item->payload['in_stock'] ? '🟢 Back in stock' : '🔴 Sold out or gone';
        }

        return $lines;
    }

    private function priceLine(ImportBatchItem $item): string
    {
        $quote = $this->calculator->quote($this->pricingRule->quoteInput(
            $item->batch->supplier,
            (string) $item->payload['cost_credits'],
            $item->pricing_override ?? [],
        ));
        $rate = isset($item->pricing_override['manual_npr_per_credit']) ? ' · 💱 Rs. '.$item->pricing_override['manual_npr_per_credit'].'/credit' : '';

        if ($quote['selling_price_npr'] === null) {
            return '⚠️ <i>No price yet: add a top-up or set a credit rate.</i>'.$rate;
        }

        return '💰 Sells at <b>Rs. '.number_format((float) $quote['selling_price_npr']).'</b> · cost Rs. '.number_format((float) $quote['total_cost_npr'], 2).$rate;
    }

    private function validationError(string $field, string $value): ?string
    {
        return match ($field) {
            'product_title', 'variant_name' => $value === '' || mb_strlen($value) > 255 ? 'A name needs 1 to 255 characters.' : null,
            'description' => match (true) {
                $value === '' => 'The description cannot be empty.',
                ! $this->guestCopy->isOneParagraph($value) => 'Keep the description to one paragraph.',
                mb_strlen($value) > CatalogBotActions::DESCRIPTION_MAX_LENGTH => 'Keep the description under '.CatalogBotActions::DESCRIPTION_MAX_LENGTH.' characters.',
                default => $this->guestCopy->message($value, 'The description'),
            },
            'credit_rate' => ! is_numeric($value) || (float) $value < 0 || (float) $value > 99999999 ? 'Send a rate in rupees, like 140, or 0 to clear it.' : null,
            default => 'That field cannot be edited here.',
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function footer(ImportBatch $batch): array
    {
        return [
            $this->callbacks->button('◀️ Batches', 'batch.index'),
            $this->callbacks->menuButton(),
            Keyboard::link('🌐 Admin', route('admin.imports.show', $batch)),
        ];
    }

    private function notPending(): BotReply
    {
        return new BotReply('👌 That batch is no longer waiting for review.', [[$this->callbacks->button('◀️ Batches', 'batch.index'), $this->callbacks->menuButton()]]);
    }

    private function decisionIcon(ImportBatchItem $item): string
    {
        return match ($item->decision) {
            null => '⚪',
            ImportItemDecision::NewProduct => '✨',
            ImportItemDecision::NewVariant => '➕',
            ImportItemDecision::Link => '🔗',
            ImportItemDecision::Skip => '⏭',
            ImportItemDecision::Apply => '✔️',
        };
    }

    private function kindIcon(ImportItemKind $kind): string
    {
        return match ($kind) {
            ImportItemKind::New => '🆕',
            ImportItemKind::Changed => '✏️',
            ImportItemKind::Missing => '👻',
        };
    }

    private function credits(mixed $credits): string
    {
        return $credits === null ? '—' : rtrim(rtrim((string) $credits, '0'), '.');
    }
}
