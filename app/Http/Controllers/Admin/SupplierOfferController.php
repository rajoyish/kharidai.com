<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CatalogChangeSource;
use App\Http\Controllers\Concerns\FlashesToasts;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SupplierOffer;
use App\Services\Procurement\ActiveOfferSelector;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Supplier offers for one variant, managed by hand from its pricing page.
 *
 * Every change re-runs the active offer choice, so the variant's supplier and
 * credit cost always follow the offers. The selling price never changes here.
 */
class SupplierOfferController extends Controller
{
    use FlashesToasts;

    public function __construct(private readonly ActiveOfferSelector $selector) {}

    public function store(Request $request, Product $product, ProductVariant $variant): RedirectResponse
    {
        $validated = $this->validatedOffer($request, $variant);

        $variant->supplierOffers()->create([
            ...$validated,
            'supplier_item_key' => 'manual:'.Str::ulid(),
            'last_seen_at' => now(),
            'last_changed_at' => now(),
        ]);

        return $this->reselected($request, $variant, 'Offer added.');
    }

    public function update(Request $request, Product $product, ProductVariant $variant, SupplierOffer $supplierOffer): RedirectResponse
    {
        $supplierOffer->fill($this->validatedOffer($request, $variant, $supplierOffer));

        if ($supplierOffer->isDirty(['cost_credits', 'in_stock'])) {
            $supplierOffer->last_changed_at = now();
        }

        $supplierOffer->save();

        return $this->reselected($request, $variant, 'Offer saved.');
    }

    public function destroy(Request $request, Product $product, ProductVariant $variant, SupplierOffer $supplierOffer): RedirectResponse
    {
        $supplierOffer->delete();

        return $this->reselected($request, $variant->refresh(), 'Offer removed.');
    }

    public function pin(Request $request, Product $product, ProductVariant $variant, SupplierOffer $supplierOffer): RedirectResponse
    {
        $variant->forceFill(['pinned_supplier_offer_id' => $supplierOffer->id])->save();

        return $this->reselected($request, $variant, 'Offer pinned. The automatic choice will not override it.');
    }

    public function unpin(Request $request, Product $product, ProductVariant $variant): RedirectResponse
    {
        $variant->forceFill(['pinned_supplier_offer_id' => null])->save();

        return $this->reselected($request, $variant, 'Pin removed. The cheapest offer in stock is used again.');
    }

    private function reselected(Request $request, ProductVariant $variant, string $message): RedirectResponse
    {
        $this->selector->reselect($variant, CatalogChangeSource::AdminPanel, $request->user());
        $this->toast('success', $message);

        return redirect()->back();
    }

    /**
     * One supplier may offer a variant only once.
     *
     * @return array{supplier_id: int, supplier_item_name: string, cost_credits: string, in_stock: bool}
     */
    private function validatedOffer(Request $request, ProductVariant $variant, ?SupplierOffer $supplierOffer = null): array
    {
        $validated = $request->validate([
            'supplier_id' => [
                'required',
                'integer',
                'exists:suppliers,id',
                Rule::unique('supplier_offers')->where('product_variant_id', $variant->id)->ignore($supplierOffer?->id),
            ],
            'supplier_item_name' => 'required|string|max:255',
            'cost_credits' => ['required', WalletTopUpController::CREDITS_RULE, 'not_regex:/^0+(\.0+)?$/'],
            'in_stock' => 'required|boolean',
        ], [
            'supplier_id.unique' => 'This supplier already has an offer for this variant.',
            'cost_credits.regex' => 'Enter a number like 2.04 (max 8 decimals).',
            'cost_credits.not_regex' => 'Must be more than 0.',
        ]);

        return [
            'supplier_id' => (int) $validated['supplier_id'],
            'supplier_item_name' => $validated['supplier_item_name'],
            'cost_credits' => $validated['cost_credits'],
            'in_stock' => (bool) $validated['in_stock'],
        ];
    }
}
