<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CostBasis;
use App\Enums\PriceRounding;
use App\Enums\PriceSnapshotSource;
use App\Enums\ProductType;
use App\Http\Controllers\Concerns\FlashesToasts;
use App\Http\Controllers\Controller;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\TermsPreset;
use App\Models\VariantPriceSnapshot;
use App\Services\Procurement\PriceCalculator;
use App\Services\Procurement\VariantPriceHistory;
use App\Services\Procurement\WalletLedger;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ProductVariantController extends Controller
{
    use FlashesToasts;

    /** The Create form prices the new variant with the calculator. */
    public const PRICED_BY_CALCULATOR = 'calculator';

    /** The Create form takes a selling price typed in by hand. */
    public const PRICED_BY_HAND = 'manual';

    public function __construct(private readonly VariantPriceHistory $priceHistory) {}

    public function index(Product $product, PriceCalculator $calculator): Response
    {
        $variants = $product->variants()
            ->with(['supplier', 'latestCalculatorSnapshot'])
            ->latest()
            ->get();

        return Inertia::render('Admin/ProductVariants/Index', [
            'product' => $product,
            // Admins are the only audience allowed to see wholesale cost, which
            // the model hides from serialization by default.
            'variants' => $variants->map(fn (ProductVariant $variant): array => [
                ...$variant->makeVisible(ProductVariant::PROCUREMENT_FIELDS)
                    ->makeHidden(['supplier', 'latestCalculatorSnapshot'])
                    ->toArray(),
                'supplier_name' => $variant->supplier?->name,
                // What the variant's supplier cost lands at today, so a price set
                // against cheaper credits shows up before it erodes the margin.
                'current_cost_npr' => ($cost = $calculator->currentLandedCost(
                    $variant,
                    $variant->latestCalculatorSnapshot?->cost_basis ?? CostBasis::Fifo,
                )) === null ? null : round($cost + ($variant->latestCalculatorSnapshot?->extra_cost_npr ?? 0), 2),
            ]),
        ]);
    }

    public function create(Product $product, WalletLedger $ledger): Response
    {
        $suppliers = VariantPricingController::supplierOptions($ledger);

        // A new variant is usually bought the same way as its siblings, so the
        // calculator starts from the product's most recent calculation.
        $lastCalculation = VariantPriceSnapshot::query()
            ->whereIn('product_variant_id', $product->variants()->select('id'))
            ->where('source', PriceSnapshotSource::Calculator)
            ->latest('id')
            ->first();

        return Inertia::render('Admin/ProductVariants/Create', [
            'product' => $product,
            'suppliers' => $suppliers,
            'defaults' => [
                'supplier_id' => $lastCalculation?->supplier_id ?? $suppliers->first()['id'] ?? null,
                'cost_basis' => $suppliers->isEmpty() ? CostBasis::Manual->value : ($lastCalculation?->cost_basis->value ?? CostBasis::Fifo->value),
                'manual_npr_per_credit' => $lastCalculation?->cost_basis === CostBasis::Manual ? $lastCalculation->npr_per_credit : '',
                'extra_cost_npr' => $lastCalculation?->extra_cost_npr ?? '',
                'profit_mode' => $lastCalculation?->target_margin_percent !== null ? 'margin' : 'amount',
                'target_profit_npr' => $lastCalculation?->target_profit_npr ?? '',
                'target_margin_percent' => $lastCalculation?->target_margin_percent ?? '',
                'rounding' => $lastCalculation?->rounding->value ?? PriceRounding::NearestRupee->value,
            ],
            ...VariantPricingController::calculatorOptions(),
            ...TermsPresetController::formOptions($product),
        ]);
    }

    /**
     * Create a variant priced either by the calculator, which records its
     * cost inputs as the first history row, or by a price typed by hand.
     */
    public function store(Request $request, Product $product): RedirectResponse
    {
        $pricedBy = $request->validate([
            'pricing_mode' => ['nullable', Rule::in([self::PRICED_BY_CALCULATOR, self::PRICED_BY_HAND])],
        ])['pricing_mode'] ?? self::PRICED_BY_HAND;

        if ($pricedBy === self::PRICED_BY_HAND) {
            $variant = $product->variants()->create($this->validatedData($request, $product));
            $this->priceHistory->recordManualChange($variant, $request->user());

            $this->toast('success', 'Variant created successfully.', action: $this->storefrontAction($product));

            return redirect()->route('admin.products.variants.index', $product);
        }

        $attributes = Arr::except($this->validatedData($request, $product, requiresPrice: false), ['price_npr', 'purchase_price_npr']);
        $input = VariantPricingController::validateCalculatorInput($request);

        if ($this->priceHistory->createFromQuote($product, $attributes, $input, $request->user()) === null) {
            return redirect()->back()->withInput()->withErrors(['supplier_cost_credits' => 'Add a top-up first, or type your own credit price.']);
        }

        $this->toast('success', 'Variant created successfully.', action: $this->storefrontAction($product));

        return redirect()->route('admin.products.variants.index', $product);
    }

    public function edit(Product $product, ProductVariant $variant): Response
    {
        return Inertia::render('Admin/ProductVariants/Edit', [
            'product' => $product,
            'variant' => $variant->makeVisible([...ProductVariant::PROCUREMENT_FIELDS, 'hidden_description', 'terms_preset_id']),
            ...TermsPresetController::formOptions($product),
        ]);
    }

    public function update(Request $request, Product $product, ProductVariant $variant): RedirectResponse
    {
        $variant->update($this->validatedData($request, $product));
        $this->priceHistory->recordManualChange($variant, $request->user());

        $this->toast('success', 'Variant updated successfully.', action: $this->storefrontAction($product));

        return redirect()->route('admin.products.variants.index', $product);
    }

    /**
     * Validate and normalize the variant payload. A variant carries one
     * shipping weight; color and size are option lists trimmed of blanks.
     *
     * Members-only details exist for digital products only, as on the product
     * itself. An emptied editor still submits markup (`<p></p>`), so a value
     * with no text is stored as null: the variant then shows the product's own
     * members-only details.
     *
     * Picking a preset sends its id instead of text: the variant copies the
     * preset's body when it saves (see ProductVariant), so the editor's own
     * rendering of that body can never unlink it by differing by a tag.
     *
     * @return array<string, mixed>
     */
    protected function validatedData(Request $request, Product $product, bool $requiresPrice = true): array
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'details' => 'nullable|string',
            'hidden_description' => 'nullable|string',
            'terms_preset_id' => ['nullable', 'integer', Rule::exists(TermsPreset::class, 'id')],
            'price_npr' => [$requiresPrice ? 'required' : 'nullable', 'numeric', 'min:0'],
            'purchase_price_npr' => 'nullable|numeric|min:0',
            'show_pricing' => 'nullable|boolean',
            'in_stock' => 'sometimes|boolean',
            'validity_months' => 'nullable|integer|min:1|max:120',
            'colors' => 'nullable|array',
            'colors.*' => 'nullable|string|max:255',
            'sizes' => 'nullable|array',
            'sizes.*' => 'nullable|string|max:255',
            'weight_kg' => 'nullable|numeric|min:0',
            'ships_individually' => 'nullable|boolean',
            'advance_payment_percent' => 'nullable|integer|min:0|max:100',
        ]);

        $validated['colors'] = array_values(array_filter(
            array_map('trim', $validated['colors'] ?? []),
            fn (string $color): bool => $color !== '',
        ));
        $validated['sizes'] = array_values(array_filter(
            array_map('trim', $validated['sizes'] ?? []),
            fn (string $size): bool => $size !== '',
        ));

        $isDigital = $product->type === ProductType::Digital;
        $validated['terms_preset_id'] = $isDigital ? ($validated['terms_preset_id'] ?? null) : null;

        if ($validated['terms_preset_id'] !== null) {
            unset($validated['hidden_description']);

            return $validated;
        }

        $hiddenDescription = $validated['hidden_description'] ?? null;
        $validated['hidden_description'] = $isDigital && self::hasEditorText($hiddenDescription)
            ? $hiddenDescription
            : null;

        return $validated;
    }

    /**
     * Whether rich-editor HTML holds anything a reader would see. An emptied
     * editor still submits markup such as `<p></p>`.
     */
    public static function hasEditorText(?string $html): bool
    {
        // Decoded `&nbsp;` is a non-breaking space, which trim() keeps.
        return $html !== null
            && preg_replace('/[\s\x{00A0}]+/u', '', html_entity_decode(strip_tags($html, '<img>'))) !== '';
    }

    /**
     * Mark a variant in or out of stock. An out-of-stock variant disappears
     * from the storefront, and the product is unlisted once every variant is.
     */
    public function toggleStock(Product $product, ProductVariant $variant): RedirectResponse
    {
        $variant->update(['in_stock' => ! $variant->in_stock]);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $variant->in_stock
                ? "\"{$variant->name}\" is back in stock on the storefront."
                : "\"{$variant->name}\" is out of stock and hidden from the storefront.",
        ]);

        return to_route('admin.products.variants.index', $product);
    }

    public function destroy(Product $product, ProductVariant $variant): RedirectResponse
    {
        try {
            $variant->deleteOrFail();
        } catch (QueryException $exception) {
            if ($exception->getCode() !== '23000' || ! OrderItem::where('product_variant_id', $variant->id)->exists()) {
                throw $exception;
            }

            Inertia::flash('toast', ['type' => 'error', 'message' => 'This variant is part of an order and must be kept for order history.']);

            return to_route('admin.products.variants.index', $product);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Variant deleted successfully.']);

        return to_route('admin.products.variants.index', $product);
    }
}
