<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CostBasis;
use App\Enums\PriceRounding;
use App\Http\Controllers\Concerns\FlashesToasts;
use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Services\CatalogImport\SupplierBatchExporter;
use App\Services\Telegram\Scanner\RecipeParser;
use App\Services\Telegram\Scanner\ScanSupplier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A supplier's private bot details and the pricing rule its imported variants
 * are quoted with.
 *
 * The bot username and login details are write-only in the form: a page only
 * learns whether each is set, a blank field keeps the stored value, and a
 * ticked "clear" box removes it. The bot username can still be copied, fetched
 * only when asked for so it never sits in the page props or browser history.
 */
class SupplierAutomationController extends Controller
{
    use FlashesToasts;

    /**
     * What the supplier page shows about the bot details and pricing rule.
     *
     * The bot username and login details are sent only as whether each is
     * set. The scan recipe is sent whole, so a pattern can be fixed in place
     * instead of pasting the recipe again from somewhere else.
     *
     * @return array<string, mixed>
     */
    public static function settings(Supplier $supplier): array
    {
        return [
            'has_telegram_bot_username' => $supplier->telegram_bot_username !== null,
            'has_credentials' => $supplier->credentials !== null,
            'has_scan_recipe' => $supplier->scan_recipe !== null,
            'scan_recipe' => $supplier->scan_recipe === null
                ? null
                : json_encode($supplier->scan_recipe, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'scan_enabled' => $supplier->scan_enabled,
            'is_verified' => $supplier->is_verified,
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
                'task' => self::scanTask($supplier),
            ],
        ];
    }

    /**
     * The scan "Scan now" asked for, while it is queued or running, in the
     * shape the admin's progress bars take; null once it has finished.
     *
     * A start older than the scanner's time limit is a run that died without
     * reporting back, so it no longer counts as running.
     *
     * @return array{status: 'pending'|'running', requested_at: string|null, starts_at: string|null, started_at: string|null, expected_seconds: int|null}|null
     */
    private static function scanTask(Supplier $supplier): ?array
    {
        $isRunning = $supplier->scan_started_at !== null
            && $supplier->scan_started_at->isAfter(now()->subSeconds((int) config('telegram.scanner.timeout_seconds') + 60));

        if (! $isRunning && $supplier->scan_requested_at === null) {
            return null;
        }

        return [
            'status' => $isRunning ? 'running' : 'pending',
            'requested_at' => $supplier->scan_requested_at?->toIso8601String(),
            'starts_at' => $supplier->scan_requested_at === null ? null : SupplierBatchExporter::startsAt($supplier->scan_requested_at)->toIso8601String(),
            'started_at' => $isRunning ? $supplier->scan_started_at->toIso8601String() : null,
            'expected_seconds' => $supplier->last_scan_seconds,
        ];
    }

    /**
     * The supplier's bot username, for the copy button on the supplier page.
     */
    public function botUsername(Supplier $supplier): JsonResponse
    {
        abort_if($supplier->telegram_bot_username === null, 404);

        return response()->json(['telegram_bot_username' => $supplier->telegram_bot_username]);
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
            'is_verified' => 'sometimes|boolean',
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
            'is_verified' => $validated['is_verified'] ?? $supplier->is_verified,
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
