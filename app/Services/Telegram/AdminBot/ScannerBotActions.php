<?php

namespace App\Services\Telegram\AdminBot;

use App\Casts\WalletCredits;
use App\Enums\ImportBatchSource;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Procurement\BotWalletCheck;
use App\Services\Telegram\Scanner\ApplyScanObservations;
use App\Services\Telegram\Scanner\RecipeParser;
use App\Services\Telegram\Scanner\ScanSupplier;
use Illuminate\Support\Str;

/**
 * The supplier scanner in the admin bot: its health, "scan now", and reading
 * a message the admin forwards from a supplier's bot.
 */
class ScannerBotActions
{
    public function __construct(
        private readonly CallbackStore $callbacks,
        private readonly ScanSupplier $scanner,
        private readonly RecipeParser $parser,
        private readonly ApplyScanObservations $observations,
        private readonly BotWalletCheck $walletCheck,
    ) {}

    public function status(): BotReply
    {
        $suppliers = Supplier::query()->where('scan_enabled', true)->orderBy('name')->get();
        $lines = ['🛰 <b>Supplier scanner</b>'];

        if (($blocked = $this->scanner->blockedReason()) !== null) {
            $lines[] = '⛔ '.e($blocked);
        }

        if ($suppliers->isEmpty()) {
            $lines[] = '<i>No supplier has scanning switched on.</i>';

            return new BotReply(implode("\n", $lines), [[$this->callbacks->menuButton()]]);
        }

        $lines[] = '';
        $scanButtons = [];

        foreach ($suppliers as $supplier) {
            [$icon, $state] = match (true) {
                ! $supplier->isScannable() => ['⚪', 'needs a bot username and recipe'],
                $supplier->last_scan_error_code !== null => ['⚠️', $supplier->last_scan_error_code.': '.Str::limit((string) $supplier->last_scan_error, 80)],
                $supplier->last_scanned_at !== null => ['🟢', 'scanned '.$supplier->last_scanned_at->diffForHumans()],
                default => ['🆕', 'never scanned'],
            };

            if ($supplier->scan_paused_until?->isFuture()) {
                $icon = '⏸';
                $state .= ' · paused until '.$supplier->scan_paused_until->diffForHumans();
            }

            $lines[] = $icon.' <b>'.e($supplier->name).'</b> · '.e($state);

            if ($supplier->isScannable()) {
                $scanButtons[] = $this->callbacks->button('🔄 '.Str::limit($supplier->name, 24), 'scanner.scan_now', ['id' => $supplier->id]);
            }
        }

        $keyboard = Keyboard::grid($scanButtons);
        $keyboard[] = [$this->callbacks->button('🔃 Refresh', 'scanner.status'), $this->callbacks->menuButton()];

        return new BotReply(implode("\n", $lines), $keyboard);
    }

    public function scanNow(int $id): BotReply
    {
        $supplier = Supplier::query()->find($id);

        if ($supplier === null) {
            return BotReply::text('🤷 That supplier no longer exists.');
        }

        $back = [[$this->callbacks->button('◀️ Scanner', 'scanner.status'), $this->callbacks->menuButton()]];

        if (($reason = $this->scanner->requestScan($supplier)) !== null) {
            return new BotReply('⛔ Cannot scan '.e($supplier->name).': '.e($reason), $back);
        }

        return new BotReply('⏳ Scan of <b>'.e($supplier->name).'</b> requested. It runs within five minutes; changes and new items will be reported here.', $back);
    }

    /**
     * Read prices and stock, and the wallet balance, from a message forwarded
     * from a supplier's bot.
     *
     * Only what the message shows is recorded: a forwarded message is never
     * the whole catalog, so nothing is marked missing. A wallet balance is
     * kept to check the ledger against, never to change it.
     *
     * @param  array<string, mixed>  $message
     */
    public function readForwardedMessage(array $message, User $admin): BotReply
    {
        $username = $message['forward_origin']['sender_user']['username'] ?? null;

        if (! is_string($username) || $username === '') {
            return BotReply::text('📨 Forward a message from a supplier\'s bot. This one does not show which bot sent it.');
        }

        $supplier = Supplier::query()
            ->whereNotNull('telegram_bot_username')
            ->get()
            ->first(fn (Supplier $candidate): bool => strcasecmp(ltrim((string) $candidate->telegram_bot_username, '@'), $username) === 0);

        if ($supplier === null) {
            return BotReply::text('🚫 @'.e($username).' is not a supplier bot. Add it to a supplier\'s automation settings first.');
        }

        if ($supplier->scan_recipe === null) {
            return BotReply::text('📭 '.e($supplier->name).' has no scan recipe, so its messages cannot be read yet.');
        }

        $recipe = (array) $supplier->scan_recipe;
        $text = (string) ($message['text'] ?? $message['caption'] ?? '');
        $walletCredits = $this->parser->walletBalance($recipe, $text);
        $items = $this->parser->parse($recipe, [['text' => $text, 'source_button' => null]]);

        if ($items === [] && $walletCredits === null) {
            return BotReply::text('🤷 No prices or wallet balance found in that message with '.e($supplier->name).'\'s recipe.');
        }

        $lines = [];
        $keyboard = [];

        if ($walletCredits !== null) {
            $lines[] = $this->walletSummary($supplier, $walletCredits);

            if ($supplier->is_verified) {
                $keyboard[] = [Keyboard::link('💳 Open supplier', route('admin.suppliers.show', $supplier))];
            }
        }

        if ($items !== []) {
            $applied = $this->observations->apply($supplier, $items, false, ImportBatchSource::Forward, $admin);
            $lines[] = '📨 <b>'.e($supplier->name).'</b>: read '.count($items).' item(s), '.$applied['updated'].' price or stock change(s) applied.';

            if ($applied['batch'] !== null) {
                $lines[] = "📥 Import batch #{$applied['batch']->id} has items to review.";
                $keyboard[] = [$this->callbacks->button('📦 Review batch', 'batch.show', ['id' => $applied['batch']->id])];
            }
        }

        return new BotReply(implode("\n\n", $lines), $keyboard);
    }

    /**
     * Record the wallet balance the supplier's bot showed and say how it
     * compares with the ledger. Only verified suppliers are checked; the
     * ledger itself is never changed here.
     */
    private function walletSummary(Supplier $supplier, string $walletCredits): string
    {
        $name = '<b>'.e($supplier->name).'</b>';

        if (! $supplier->is_verified) {
            return '💳 '.$name.' is not a verified supplier, so its wallet balance was not recorded. Mark it verified on the supplier page to check its wallet.';
        }

        $check = $this->walletCheck->record($supplier, $walletCredits);
        $bot = $this->credits($check['bot_units']);
        $ledger = $this->credits($check['ledger_units']);
        $difference = $this->credits(abs($check['difference_units']));

        return match (true) {
            $check['difference_units'] === 0 => "✅ {$name} wallet synced: the bot shows {$bot} credits, the same as the ledger.",
            $check['difference_units'] > 0 => "⚠️ {$name} wallet synced: the bot shows {$bot} credits but the ledger has {$ledger}. The bot has {$difference} more: a top-up the ledger has not recorded yet. Add it on the supplier page.",
            default => "⚠️ {$name} wallet synced: the bot shows {$bot} credits but the ledger has {$ledger}. The bot has {$difference} less: spending the ledger has not recorded yet. Add the missing purchases on the supplier page.",
        };
    }

    private function credits(int $units): string
    {
        return rtrim(rtrim(WalletCredits::toDecimal($units), '0'), '.');
    }
}
