<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CostBasis;
use App\Enums\ImportBatchSource;
use App\Enums\ImportItemDecision;
use App\Enums\ImportItemKind;
use App\Enums\ImportItemStatus;
use App\Http\Controllers\Concerns\FlashesToasts;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\ImportBatchItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Services\CatalogImport\ApplyImportBatch;
use App\Services\CatalogImport\CreditTextSanitizer;
use App\Services\CatalogImport\ImportBatchBuilder;
use App\Services\CatalogImport\ImportBatchSchema;
use App\Services\CatalogImport\ImportBuildResult;
use App\Services\CatalogImport\ImportFileCheck;
use App\Services\Procurement\PriceCalculator;
use App\Services\Procurement\SupplierPricingRule;
use App\Services\Telegram\Scanner\ScanSupplier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Review and approve supplier catalogs before they reach the store.
 *
 * Batches come from scans, forwarded messages, or a JSON file (written by a
 * local agent) uploaded here. Nothing is applied until approved. The page
 * also exports a supplier's catalog for the agent to enrich, hands it the
 * category list, and checks the enriched file before upload, so the whole
 * round trip needs no terminal.
 */
class ImportBatchController extends Controller
{
    use FlashesToasts;

    private const PER_PAGE = 20;

    public function __construct(
        private readonly ApplyImportBatch $applier,
        private readonly PriceCalculator $calculator,
        private readonly SupplierPricingRule $pricingRule,
    ) {}

    public function index(ScanSupplier $scanner): Response
    {
        $batches = ImportBatch::query()
            ->with(['supplier:id,name', 'creator:id,name'])
            ->withCount([
                'items',
                'items as pending_items_count' => fn ($query) => $query->where('status', ImportItemStatus::Pending),
            ])
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->through(fn (ImportBatch $batch): array => [
                'id' => $batch->id,
                'supplier_name' => $batch->supplier->name,
                'source_label' => $batch->source->label(),
                'status' => $batch->status->value,
                'status_label' => $batch->status->label(),
                'items_count' => $batch->getAttribute('items_count'),
                'pending_items_count' => $batch->getAttribute('pending_items_count'),
                'creator_name' => $batch->creator?->name,
                'created_at' => $batch->created_at?->toIso8601String(),
            ]);

        return Inertia::render('Admin/Imports/Index', [
            'batches' => $batches,
            'suppliers' => Supplier::query()->orderBy('name')->get()->map(fn (Supplier $supplier): array => [
                'id' => $supplier->id,
                'name' => $supplier->name,
                'is_scannable' => $supplier->isScannable(),
            ]),
            'scannerBlockedReason' => $scanner->blockedReason(),
            'exports' => SupplierCatalogExportController::summaries(),
            'categories' => $this->categoryReference(),
        ]);
    }

    /**
     * Check an enriched file as an upload would, without creating a batch:
     * the panel's `suppliers:validate-batch`.
     */
    public function check(Request $request, ImportFileCheck $checker): JsonResponse
    {
        $request->validate([
            'supplier_id' => 'nullable|integer|exists:suppliers,id',
            'file' => 'required|file|max:'.ImportBatchSchema::MAX_UPLOAD_KB,
        ]);

        $data = $checker->decode((string) $request->file('file')->get());

        $supplier = $request->filled('supplier_id') ? Supplier::query()->findOrFail($request->integer('supplier_id')) : null;

        return response()->json($checker->check($data, $supplier));
    }

    /**
     * Every category as `slug`, `name` and `type`, for the agent enriching a
     * file to choose `product.category_slugs` from.
     */
    public function categories(): JsonResponse
    {
        return response()
            ->json($this->categoryReference(), options: JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            ->header('Content-Disposition', 'attachment; filename="categories.json"')
            ->header('Cache-Control', 'no-store');
    }

    /**
     * @return list<array{slug: string, name: string, type: string|null}>
     */
    private function categoryReference(): array
    {
        return Category::query()
            ->orderBy('slug')
            ->get(['slug', 'name', 'type'])
            ->map(fn (Category $category): array => [
                'slug' => $category->slug,
                'name' => $category->name,
                'type' => $category->type?->value,
            ])
            ->all();
    }

    /**
     * Upload a JSON catalog file and turn it into a batch.
     */
    public function store(Request $request, ImportBatchSchema $schema, ImportBatchBuilder $builder, ImportFileCheck $checker): RedirectResponse
    {
        $request->validate([
            'supplier_id' => 'required|integer|exists:suppliers,id',
            'file' => 'required|file|max:'.ImportBatchSchema::MAX_UPLOAD_KB,
            'include_ignored' => 'sometimes|boolean',
        ]);

        $decoded = $checker->decode((string) $request->file('file')->get());

        try {
            $upload = $schema->validate($decoded);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['file' => array_slice($exception->validator->errors()->all(), 0, 5)]);
        }

        $result = $builder->build(
            Supplier::query()->findOrFail($request->integer('supplier_id')),
            ImportBatchSource::Upload,
            $upload['items'],
            $request->user(),
            $upload['full_catalog'],
            $request->boolean('include_ignored'),
        );

        $this->toast('success', $this->uploadMessage($result));

        return $result->batch === null
            ? redirect()->route('admin.imports.index')
            : redirect()->route('admin.imports.show', $result->batch);
    }

    /**
     * Say what the upload did, including the items that did not go into the new batch.
     */
    private function uploadMessage(ImportBuildResult $result): string
    {
        $isUnchanged = $result->batch === null && $result->refreshedCount === 0 && $result->heldKeys === [] && $result->ignoredKeys === [] && $result->soldOutKeys === [];

        if ($isUnchanged) {
            return 'Nothing new: the catalog already matches this file.';
        }

        $sentences = [$result->batch === null ? 'No new batch.' : 'Batch created. Review it below.'];

        if ($result->refreshedCount > 0) {
            $sentences[] = trans_choice('{1} Updated 1 item already waiting in an earlier batch.|[2,*] Updated :count items already waiting in an earlier batch.', $result->refreshedCount);
        }

        if ($result->heldKeys !== []) {
            $sentences[] = trans_choice('{1} Left out 1 item already waiting in an earlier batch as a change: review that batch first.|[2,*] Left out :count items already waiting in an earlier batch as changes: review that batch first.', count($result->heldKeys));
        }

        if ($result->ignoredKeys !== []) {
            $sentences[] = trans_choice('{1} Left out 1 item skipped before (:keys). Upload again with “Include items skipped before” to review it.|[2,*] Left out :count items skipped before (:keys). Upload again with “Include items skipped before” to review them.', count($result->ignoredKeys), [
                // Keys come from the supplier's file unchanged, so they can name a coin.
                'keys' => Str::limit(app(CreditTextSanitizer::class)->clean(implode(', ', $result->ignoredKeys)), 120),
            ]);
        }

        if ($result->soldOutKeys !== []) {
            $sentences[] = trans_choice('{1} Left out 1 sold-out item that is not in the catalog yet.|[2,*] Left out :count sold-out items that are not in the catalog yet.', count($result->soldOutKeys));
        }

        return implode(' ', $sentences);
    }

    public function show(ImportBatch $import): Response
    {
        $import->load(['supplier', 'items' => fn ($query) => $query->orderBy('kind')->orderBy('id')]);

        $variantLabels = ProductVariant::query()
            ->with('product:id,title')
            ->get(['id', 'product_id', 'name'])
            ->mapWithKeys(fn (ProductVariant $variant): array => [$variant->id => $variant->product->title.' · '.$variant->name]);

        return Inertia::render('Admin/Imports/Show', [
            'batch' => [
                'id' => $import->id,
                'supplier_name' => $import->supplier->name,
                'source_label' => $import->source->label(),
                'status' => $import->status->value,
                'status_label' => $import->status->label(),
                'created_at' => $import->created_at?->toIso8601String(),
            ],
            'items' => $import->items->map(fn (ImportBatchItem $item): array => [
                'id' => $item->id,
                'kind' => $item->kind->value,
                'kind_label' => $item->kind->label(),
                'key' => $item->supplier_item_key,
                'payload' => $item->payload,
                'suggestions' => collect($item->suggested_variant_ids ?? [])
                    ->filter(fn (int $id): bool => $variantLabels->has($id))
                    ->map(fn (int $id): array => ['id' => $id, 'label' => $variantLabels[$id]])
                    ->values()
                    ->all(),
                'decision' => $item->decision?->value,
                'target_product_id' => $item->target_product_id,
                'target_variant_id' => $item->target_variant_id,
                'manual_npr_per_credit' => $item->pricing_override['manual_npr_per_credit'] ?? null,
                'status' => $item->status->value,
                'is_sold_out' => $item->kind === ImportItemKind::New && $item->isSoldOut(),
                'error' => $item->error,
                'quote' => $this->quoteFor($import->supplier, $item),
            ])->values(),
            'variantOptions' => $variantLabels->map(fn (string $label, int $id): array => ['id' => $id, 'label' => $label])->values(),
            'productOptions' => Product::query()->orderBy('title')->get(['id', 'title'])->map(fn (Product $product): array => ['id' => $product->id, 'label' => $product->title]),
            'decisions' => array_map(fn (ImportItemDecision $decision): array => ['value' => $decision->value, 'label' => $decision->label()], ImportItemDecision::cases()),
        ]);
    }

    /**
     * Record what approving one item will do.
     */
    public function updateItem(Request $request, ImportBatch $import, ImportBatchItem $item): RedirectResponse
    {
        abort_unless($import->isPending() && $item->isPending(), 409, 'This item can no longer be changed.');

        $validated = $request->validate([
            'decision' => ['required', Rule::enum(ImportItemDecision::class)->only($this->allowedDecisions($item))],
            'target_variant_id' => ['nullable', 'required_if:decision,link', 'integer', 'exists:product_variants,id'],
            'target_product_id' => ['nullable', 'required_if:decision,new_variant', 'integer', 'exists:products,id'],
            'manual_npr_per_credit' => 'nullable|numeric|gt:0|max:99999999',
        ], [
            'target_variant_id.required_if' => 'Choose the variant to link to.',
            'target_product_id.required_if' => 'Choose the product to add the variant to.',
            ...($item->kind === ImportItemKind::New && $item->isSoldOut()
                ? ['decision.enum' => 'This item is sold out at the supplier, so it cannot be added to the catalog yet. Link it to an existing variant or skip it.']
                : []),
        ]);

        $item->update([
            'decision' => $validated['decision'],
            'target_variant_id' => $validated['decision'] === ImportItemDecision::Link->value ? $validated['target_variant_id'] : ($item->kind === ImportItemKind::New ? null : $item->target_variant_id),
            'target_product_id' => $validated['decision'] === ImportItemDecision::NewVariant->value ? $validated['target_product_id'] : null,
            'pricing_override' => filled($validated['manual_npr_per_credit'] ?? null)
                ? ['cost_basis' => CostBasis::Manual->value, 'manual_npr_per_credit' => (string) $validated['manual_npr_per_credit']]
                : null,
            'error' => null,
        ]);

        return redirect()->back();
    }

    /**
     * Record one decision for several waiting items at once.
     *
     * Only decisions that need no per-item target are offered: linking needs a
     * different variant for each item, so it stays a one-item choice. Every
     * item must allow the decision, or nothing is saved.
     */
    public function updateItems(Request $request, ImportBatch $import): RedirectResponse
    {
        abort_unless($import->isPending(), 409, 'This batch can no longer be changed.');

        $validated = $request->validate([
            'item_ids' => 'required|array|list|min:1',
            'item_ids.*' => 'integer|distinct',
            'decision' => ['required', Rule::enum(ImportItemDecision::class)->except([ImportItemDecision::Link])],
            'target_product_id' => ['nullable', 'required_if:decision,new_variant', 'integer', 'exists:products,id'],
            'manual_npr_per_credit' => 'nullable|numeric|gt:0|max:99999999',
        ], [
            'target_product_id.required_if' => 'Choose the product to add the variants to.',
        ]);

        $decision = ImportItemDecision::from($validated['decision']);
        $items = $import->items()->whereKey($validated['item_ids'])->where('status', ImportItemStatus::Pending)->get();

        if ($items->count() !== count($validated['item_ids'])) {
            throw ValidationException::withMessages(['item_ids' => 'Some selected items are no longer waiting. Reload the page and try again.']);
        }

        $refused = $items->reject(fn (ImportBatchItem $item): bool => in_array($decision, $this->allowedDecisions($item), true));

        if ($refused->isNotEmpty()) {
            throw ValidationException::withMessages(['decision' => "\"{$decision->label()}\" does not apply to: ".$refused->map(fn (ImportBatchItem $item): string => $item->payload['name'])->implode(', ').'.']);
        }

        $addsToCatalog = in_array($decision, [ImportItemDecision::NewVariant, ImportItemDecision::NewProduct], true);

        DB::transaction(fn () => $items->each(fn (ImportBatchItem $item) => $item->update([
            'decision' => $decision,
            'target_variant_id' => $item->kind === ImportItemKind::New ? null : $item->target_variant_id,
            'target_product_id' => $decision === ImportItemDecision::NewVariant ? $validated['target_product_id'] : null,
            'pricing_override' => $addsToCatalog && filled($validated['manual_npr_per_credit'] ?? null)
                ? ['cost_basis' => CostBasis::Manual->value, 'manual_npr_per_credit' => (string) $validated['manual_npr_per_credit']]
                : null,
            'error' => null,
        ])));

        $this->toast('success', $decision->label().' set for '.$items->count().' '.Str::plural('item', $items->count()).'.');

        return redirect()->back();
    }

    /**
     * Apply every decided item, or only the selected ones when `item_ids` is
     * given.
     */
    public function apply(Request $request, ImportBatch $import): RedirectResponse
    {
        $validated = $request->validate([
            'item_ids' => 'nullable|array|list|min:1',
            'item_ids.*' => 'integer|distinct',
        ]);

        $counts = $this->applier->apply($import, $request->user(), $validated['item_ids'] ?? null);

        $message = "{$counts['applied']} applied, {$counts['skipped']} skipped.";
        $message .= $counts['failed'] > 0 ? " {$counts['failed']} failed: see the errors below." : '';
        $message .= $counts['undecided'] > 0 ? " {$counts['undecided']} still need a decision." : '';

        $this->toast($counts['failed'] > 0 ? 'error' : 'success', $message);

        return redirect()->back();
    }

    /**
     * What a waiting item may become: a changed or missing item follows the
     * supplier or is skipped, and a sold-out new item cannot add to the catalog.
     *
     * @return list<ImportItemDecision>
     */
    private function allowedDecisions(ImportBatchItem $item): array
    {
        return match (true) {
            $item->kind !== ImportItemKind::New => [ImportItemDecision::Apply, ImportItemDecision::Skip],
            $item->isSoldOut() => [ImportItemDecision::Link, ImportItemDecision::Skip],
            default => [ImportItemDecision::Link, ImportItemDecision::NewVariant, ImportItemDecision::NewProduct, ImportItemDecision::Skip],
        };
    }

    public function reject(Request $request, ImportBatch $import): RedirectResponse
    {
        $this->applier->reject($import, $request->user());
        $this->toast('success', 'Batch rejected. Nothing in the catalog changed.');

        return redirect()->route('admin.imports.index');
    }

    /**
     * The price a new item would sell at under the supplier's rule, or why it
     * cannot be priced yet.
     *
     * @return array{selling_price_npr: float|null, total_cost_npr: float|null, warning: string|null}|null
     */
    private function quoteFor(Supplier $supplier, ImportBatchItem $item): ?array
    {
        if ($item->kind !== ImportItemKind::New || ! $item->isPending()) {
            return null;
        }

        $quote = $this->calculator->quote($this->pricingRule->quoteInput(
            $supplier,
            (string) $item->payload['cost_credits'],
            $item->pricing_override ?? [],
        ));

        return [
            'selling_price_npr' => $quote['selling_price_npr'],
            'total_cost_npr' => $quote['total_cost_npr'],
            'warning' => $quote['selling_price_npr'] === null ? 'Needs a top-up or a manual credit rate.' : ($quote['warnings'][0] ?? null),
        ];
    }
}
