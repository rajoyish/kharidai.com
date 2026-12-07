<?php

namespace App\Services\Telegram\AdminBot;

use App\Enums\ImportBatchSource;
use App\Models\Supplier;
use App\Models\User;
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
    ) {}

    public function status(): BotReply
    {
        $suppliers = Supplier::query()->where('scan_enabled', true)->orderBy('name')->get();
        $lines = ['<b>Supplier scanner</b>'];

        if (($blocked = $this->scanner->blockedReason()) !== null) {
            $lines[] = '⛔ '.e($blocked);
        }

        if ($suppliers->isEmpty()) {
            $lines[] = 'No supplier has scanning switched on.';

            return BotReply::text(implode("\n", $lines));
        }

        $keyboard = [];

        foreach ($suppliers as $supplier) {
            $state = match (true) {
                ! $supplier->isScannable() => 'needs a bot username and recipe',
                $supplier->last_scan_error_code !== null => '⚠️ '.$supplier->last_scan_error_code.': '.Str::limit((string) $supplier->last_scan_error, 80),
                $supplier->last_scanned_at !== null => 'last scan '.$supplier->last_scanned_at->diffForHumans(),
                default => 'never scanned',
            };

            if ($supplier->scan_paused_until?->isFuture()) {
                $state .= ' · paused until '.$supplier->scan_paused_until->diffForHumans();
            }

            $lines[] = '• '.e($supplier->name).': '.e($state);

            if ($supplier->isScannable()) {
                $keyboard[] = [$this->callbacks->button('Scan '.Str::limit($supplier->name, 30).' now', 'scanner.scan_now', ['id' => $supplier->id])];
            }
        }

        return new BotReply(implode("\n", $lines), $keyboard);
    }

    public function scanNow(int $id): BotReply
    {
        $supplier = Supplier::query()->find($id);

        if ($supplier === null) {
            return BotReply::text('That supplier no longer exists.');
        }

        if (($reason = $this->scanner->requestScan($supplier)) !== null) {
            return BotReply::text('Cannot scan '.e($supplier->name).': '.e($reason));
        }

        return BotReply::text('Scan of '.e($supplier->name).' requested. It runs within five minutes; changes and new items will be reported here.');
    }

    /**
     * Read prices and stock from a message forwarded from a supplier's bot.
     *
     * Only what the message shows is recorded: a forwarded message is never
     * the whole catalog, so nothing is marked missing.
     *
     * @param  array<string, mixed>  $message
     */
    public function readForwardedMessage(array $message, User $admin): BotReply
    {
        $username = $message['forward_origin']['sender_user']['username'] ?? null;

        if (! is_string($username) || $username === '') {
            return BotReply::text('Forward a message from a supplier\'s bot. This one does not show which bot sent it.');
        }

        $supplier = Supplier::query()
            ->whereNotNull('telegram_bot_username')
            ->get()
            ->first(fn (Supplier $candidate): bool => strcasecmp(ltrim((string) $candidate->telegram_bot_username, '@'), $username) === 0);

        if ($supplier === null) {
            return BotReply::text('@'.e($username).' is not a supplier bot. Add it to a supplier\'s automation settings first.');
        }

        if ($supplier->scan_recipe === null) {
            return BotReply::text(e($supplier->name).' has no scan recipe, so its messages cannot be read yet.');
        }

        $text = (string) ($message['text'] ?? $message['caption'] ?? '');
        $items = $this->parser->parse((array) $supplier->scan_recipe, [['text' => $text, 'source_button' => null]]);

        if ($items === []) {
            return BotReply::text('No prices found in that message with '.e($supplier->name).'\'s recipe.');
        }

        $applied = $this->observations->apply($supplier, $items, false, ImportBatchSource::Forward, $admin);

        $summary = e($supplier->name).': read '.count($items).' item(s), '.$applied['updated'].' price or stock change(s) applied.';

        if ($applied['batch'] !== null) {
            $summary .= "\nImport batch #{$applied['batch']->id} has items to review.";
        }

        return BotReply::text($summary);
    }
}
