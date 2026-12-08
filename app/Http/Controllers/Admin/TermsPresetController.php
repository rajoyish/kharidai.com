<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ProductType;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\TermsPreset;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Reusable members-only terms, and assigning them to many variants at once.
 */
class TermsPresetController extends Controller
{
    /**
     * `?edit={id}` opens that preset's edit dialog, so a variant form can
     * link straight to the preset it uses.
     */
    public function index(Request $request): Response
    {
        $presets = TermsPreset::query()->withCount('variants')->orderBy('name')->get();

        // Only digital products carry members-only terms.
        $variants = ProductVariant::query()
            ->with('product:id,title,type,hidden_description')
            ->whereHas('product', fn ($query) => $query->where('type', ProductType::Digital))
            ->orderBy('product_id')
            ->orderBy('name')
            ->get()
            ->map(fn (ProductVariant $variant): array => [
                'id' => $variant->id,
                'name' => $variant->name,
                'validity_months' => $variant->validity_months,
                'product_title' => $variant->product->title,
                'product_has_members_details' => ProductVariantController::hasEditorText($variant->product->getAttribute('hidden_description')),
                'terms_preset_id' => $variant->terms_preset_id,
                'has_own_terms' => $variant->terms_preset_id === null && filled($variant->hidden_description),
            ]);

        return Inertia::render('Admin/TermsPresets/Index', [
            'presets' => $presets->map(fn (TermsPreset $preset): array => [
                ...self::presetOption($preset),
                'variants_count' => $preset->variants_count,
            ]),
            'variants' => $variants,
            'editPresetId' => $request->integer('edit') ?: null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        TermsPreset::create($this->validatePreset($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Terms preset saved.']);

        return to_route('admin.terms-presets.index');
    }

    /**
     * Saving rewrites the terms of every variant linked to the preset.
     */
    public function update(Request $request, TermsPreset $termsPreset): RedirectResponse
    {
        $termsPreset->update($this->validatePreset($request));

        $linked = $termsPreset->variants()->count();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $linked === 0
                ? 'Terms preset updated.'
                : "Terms preset updated on {$linked} ".str('variant')->plural($linked).'.',
        ]);

        return to_route('admin.terms-presets.index');
    }

    /**
     * Linked variants keep the text as their own terms, so nothing a customer
     * sees changes.
     */
    public function destroy(TermsPreset $termsPreset): RedirectResponse
    {
        $wasUsed = $termsPreset->variants()->exists();
        $termsPreset->delete();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $wasUsed ? 'Terms preset deleted. Its variants keep the text as their own.' : 'Terms preset deleted.',
        ]);

        return to_route('admin.terms-presets.index');
    }

    /**
     * Link the preset to every chosen variant of a digital product, replacing
     * whatever terms each had.
     */
    public function assign(Request $request, TermsPreset $termsPreset): RedirectResponse
    {
        $validated = $request->validate([
            'variant_ids' => ['required', 'array', 'min:1'],
            'variant_ids.*' => ['integer', 'distinct'],
        ]);

        $variants = ProductVariant::query()
            ->whereKey($validated['variant_ids'])
            ->whereHas('product', fn ($query) => $query->where('type', ProductType::Digital))
            ->get();

        $variants->each(fn (ProductVariant $variant) => $variant->update(['terms_preset_id' => $termsPreset->id]));

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "\"{$termsPreset->name}\" applied to {$variants->count()} ".str('variant')->plural($variants->count()).'.',
        ]);

        return to_route('admin.terms-presets.index');
    }

    /**
     * The presets a variant form offers, and the product's own members-only
     * details: what a variant with no terms shows, and what stops a rule from
     * suggesting a preset.
     *
     * @return array{termsPresets: list<array{id: int, name: string, body: string, match_validity_months: int|null, match_name_contains: string|null}>, productHasMembersDetails: bool, productMembersDetails: string|null}
     */
    public static function formOptions(Product $product): array
    {
        $productMembersDetails = $product->getAttribute('hidden_description');
        $hasProductDetails = ProductVariantController::hasEditorText($productMembersDetails);

        return [
            'termsPresets' => TermsPreset::query()->orderBy('name')->get()
                ->map(fn (TermsPreset $preset): array => self::presetOption($preset))
                ->values()
                ->all(),
            'productHasMembersDetails' => $hasProductDetails,
            'productMembersDetails' => $hasProductDetails ? $productMembersDetails : null,
        ];
    }

    /**
     * @return array{id: int, name: string, body: string, match_validity_months: int|null, match_name_contains: string|null}
     */
    private static function presetOption(TermsPreset $preset): array
    {
        return [
            'id' => $preset->id,
            'name' => $preset->name,
            'body' => $preset->body,
            'match_validity_months' => $preset->match_validity_months,
            'match_name_contains' => $preset->match_name_contains,
        ];
    }

    /**
     * @return array{name: string, body: string, match_validity_months: int|null, match_name_contains: string|null}
     */
    private function validatePreset(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:20000', function (string $attribute, mixed $value, Closure $fail): void {
                if (! ProductVariantController::hasEditorText($value)) {
                    $fail('Write the terms customers will read.');
                }
            }],
            'match_validity_months' => ['nullable', 'integer', 'min:1', 'max:120'],
            'match_name_contains' => ['nullable', 'string', 'max:60'],
        ], [
            'body.required' => 'Write the terms customers will read.',
        ], [
            'body' => 'terms',
            'match_validity_months' => 'validity',
            'match_name_contains' => 'variant name rule',
        ]);

        return [
            'name' => $validated['name'],
            'body' => $validated['body'],
            'match_validity_months' => $validated['match_validity_months'] ?? null,
            'match_name_contains' => filled($validated['match_name_contains'] ?? null) ? trim($validated['match_name_contains']) : null,
        ];
    }
}
