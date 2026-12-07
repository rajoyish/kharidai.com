<?php

namespace App\Services\Procurement;

use App\Models\Supplier;

/**
 * The price calculator input a supplier's default pricing rule gives for an
 * item costing a number of credits.
 *
 * Imports, rescans and the admin bot quote through this, so a supplier's
 * variants are all priced the same way unless an admin overrides it.
 *
 * @phpstan-import-type QuoteInput from PriceCalculator
 */
class SupplierPricingRule
{
    /**
     * An import item may override the credit rate: `cost_basis` and
     * `manual_npr_per_credit`. Anything else in $overrides is ignored.
     *
     * @param  array<string, mixed>  $overrides
     * @return QuoteInput
     */
    public function quoteInput(Supplier $supplier, string $costCredits, array $overrides = []): array
    {
        $profitMode = $supplier->default_profit_mode === 'amount' ? 'amount' : 'margin';
        $costBasis = is_string($overrides['cost_basis'] ?? null) ? $overrides['cost_basis'] : $supplier->default_cost_basis->value;
        $manualRate = $overrides['manual_npr_per_credit'] ?? null;

        return [
            'supplier_id' => $supplier->id,
            'supplier_cost_credits' => $costCredits,
            'cost_basis' => $costBasis,
            'manual_npr_per_credit' => is_numeric($manualRate) ? (string) $manualRate : null,
            'extra_cost_npr' => 0,
            'profit_mode' => $profitMode,
            'target_profit_npr' => $profitMode === 'amount'
                ? (string) ($supplier->default_target_profit_npr ?? config('procurement.default_target_profit_npr'))
                : null,
            'target_margin_percent' => $profitMode === 'margin'
                ? (string) ($supplier->default_target_margin_percent ?? config('procurement.default_target_margin_percent'))
                : null,
            'rounding' => $supplier->default_rounding->value,
        ];
    }
}
