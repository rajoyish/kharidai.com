<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CostBasis;
use App\Enums\PriceRounding;
use App\Http\Controllers\Concerns\FlashesToasts;
use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Services\Telegram\Scanner\RecipeParser;
use App\Services\Telegram\Scanner\ScanSupplier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A supplier's private bot details and the pricing rule its imported variants
 * are quoted with.
 *
 * The bot details are write-only. A page only learns whether each is set; a
 * blank field keeps the stored value, and a ticked "clear" box removes it.
 */
class SupplierAutomationController extends Controller
{
    use FlashesToasts;

    /**
     * What the supplier page shows about the bot details and pricing rule.
     *
     * @return array<string, mixed>
     */
    public static function settings(Supplier $supplier): array
    {
        return [
            'has_telegram_bot_username' => $supplier->telegram_bot_username !== null,
            'has_credentials' => $supplier->credentials !== null,
            'has_scan_recipe' => $supplier->scan_recipe !== null,
            'scan_enabled' => $supplier->scan_enabled,
            'default_cost_basis' => $supplier->default_cost_basis->value,
            'default_profit_mode' => $supplier->default_profit_mode,
            'default_target_profit_npr' => $supplier->default_target_profit_npr,
            'default_target_margin_percent' => $supplier->default_target_margin_percent,
            'default_rounding' => $supplier->default_rounding->value,
            'shop_target_profit_npr' => (string) config('procurement.default_target_profit_npr'),
            'shop_target_margin_percent' => (string) config('procurement.default_target_margin_percent'),
            'scanner' => [
                'last_scanned_at' => $supplier->last_scanned_at?->toIso8601String(),
                'next_scan_at' => $supplier->next_scan_at?->toIso8601String(),
                'paused_until' => $supplier->scan_paused_until?->isFuture() ? $supplier->scan_paused_until->toIso8601String() : null,
                'error_code' => $supplier->last_scan_error_code,
                'error' => $supplier->last_scan_error,
                'error_at' => $supplier->last_scan_error_at?->toIso8601String(),
                'blocked_reason' => app(ScanSupplier::class)->blockedReason(),
            ],
        ];
    }

    /**
     * Run a scan at the next scheduler tick, within five minutes.
     */
    public function scanNow(Supplier $supplier, ScanSupplier $scanner): RedirectResponse
    {
        $reason = $scanner->requestScan($supplier);

        $reason === null
            ? $this->toast('success', 'Scan requested. It runs within five minutes.')
            : $this->toast('error', $reason);

        return redirect()->back();
    }

    public function update(Request $request, Supplier $supplier, RecipeParser $parser): RedirectResponse
    {
        $validated = $request->validate([
            'telegram_bot_username' => ['nullable', 'string', 'max:64', 'regex:/^@?[A-Za-z][A-Za-z0-9_]{3,}bot$/i'],
            'credentials' => 'nullable|string|max:5000',
            'scan_recipe' => 'nullable|json|max:65535',
            'clear' => 'nullable|array',
            'clear.*' => ['string', Rule::in(Supplier::SECRET_FIELDS)],
            'scan_enabled' => 'required|boolean',
            'default_cost_basis' => ['required', Rule::enum(CostBasis::class)->except([CostBasis::Manual])],
            'default_profit_mode' => 'required|in:amount,margin',
            'default_target_profit_npr' => 'nullable|numeric|min:0|max:99999999',
            'default_target_margin_percent' => 'nullable|numeric|min:0|max:95',
            'default_rounding' => ['required', Rule::enum(PriceRounding::class)],
        ], [
            'telegram_bot_username.regex' => 'Enter a bot username like @example_shop_bot.',
            'scan_recipe.json' => 'The recipe must be valid JSON.',
        ]);

        $supplier->fill([
            'scan_enabled' => $validated['scan_enabled'],
            'default_cost_basis' => $validated['default_cost_basis'],
            'default_profit_mode' => $validated['default_profit_mode'],
            'default_target_profit_npr' => $validated['default_target_profit_npr'] ?? null,
            'default_target_margin_percent' => $validated['default_target_margin_percent'] ?? null,
            'default_rounding' => $validated['default_rounding'],
        ]);

        foreach ($validated['clear'] ?? [] as $field) {
            $supplier->{$field} = null;
        }

        if (filled($validated['telegram_bot_username'] ?? null)) {
            $supplier->telegram_bot_username = '@'.ltrim($validated['telegram_bot_username'], '@');
        }

        if (filled($validated['credentials'] ?? null)) {
            $supplier->credentials = $validated['credentials'];
        }

        if (filled($validated['scan_recipe'] ?? null)) {
            $recipe = json_decode($validated['scan_recipe'], true);

            if (! is_array($recipe)) {
                throw ValidationException::withMessages(['scan_recipe' => 'The recipe must be a JSON object.']);
            }

            if (($errors = $parser->errors($recipe)) !== []) {
                throw ValidationException::withMessages(['scan_recipe' => $errors]);
            }

            $supplier->scan_recipe = $recipe;
        }

        $supplier->save();

        $this->toast('success', 'Bot and pricing settings saved.');

        return redirect()->back();
    }
}
