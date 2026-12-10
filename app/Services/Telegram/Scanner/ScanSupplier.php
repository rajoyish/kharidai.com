<?php

namespace App\Services\Telegram\Scanner;

use App\Enums\ImportBatchSource;
use App\Enums\StockSync;
use App\Models\Supplier;
use App\Services\Telegram\AdminBot\AdminNotifier;
use App\Services\Telegram\AdminBot\BotReply;
use Carbon\CarbonInterface;

/**
 * Scans one supplier's bot and records the outcome on the supplier.
 *
 * Failures never touch the catalog. Each is kept on the supplier for the
 * admin panel and sent to the admin bot, at most once per alert window:
 *
 * - FLOOD_WAIT pauses this supplier for as long as Telegram asked, plus a minute.
 * - SESSION_INVALID and ACCOUNT_BANNED switch scanning off for every supplier
 *   until someone logs the scanner account in again.
 * - A recipe that reads no items counts as broken, never as an empty catalog,
 *   so a supplier changing their bot's layout cannot mark everything sold out.
 */
class ScanSupplier
{
    public function __construct(
        private readonly ScannerProcess $process,
        private readonly ScannerSessionStore $sessions,
        private readonly RecipeParser $parser,
        private readonly ApplyScanObservations $observations,
        private readonly AdminNotifier $notifier,
    ) {}

    /**
     * Why no supplier can be scanned right now, or null when scanning works.
     */
    public function blockedReason(): ?string
    {
        if (blank(config('telegram.scanner.api_id')) || blank(config('telegram.scanner.api_hash'))) {
            return 'TELEGRAM_API_ID and TELEGRAM_API_HASH are not set.';
        }

        if (($reason = $this->sessions->disabledReason() ?? $this->sessions->foreignSessionReason()) !== null) {
            return $reason;
        }

        if (! $this->sessions->hasSession()) {
            return 'The scanner account is not logged in. Run `php artisan telegram:scanner-login`.';
        }

        return null;
    }

    /**
     * The supplier whose scan was asked for with "Scan now", else the one
     * that has waited longest, if any is due.
     */
    public function nextDue(): ?Supplier
    {
        return Supplier::query()
            ->where('scan_enabled', true)
            ->where(fn ($query) => $query->whereNull('next_scan_at')->orWhere('next_scan_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('scan_paused_until')->orWhere('scan_paused_until', '<=', now()))
            // "Scan now" goes ahead of scans that are merely overdue.
            ->orderByRaw('scan_requested_at is null')
            ->orderByRaw('next_scan_at is not null')
            ->orderBy('next_scan_at')
            ->get()
            ->first(fn (Supplier $supplier): bool => $supplier->isScannable());
    }

    /**
     * Ask for a scan at the next scheduler run.
     *
     * @return string|null Why the scan cannot run, or null when it is queued.
     */
    public function requestScan(Supplier $supplier): ?string
    {
        $reason = match (true) {
            ! $supplier->isScannable() => 'Set the bot username and a scan recipe first.',
            ! $supplier->scan_enabled => 'Switch on "Scan this supplier" first.',
            $supplier->scan_paused_until?->isFuture() === true => 'Telegram paused scanning until '.$supplier->scan_paused_until->setTimezone(config('app.shop_timezone'))->format(config('app.shop_time_format')).'.',
            default => $this->blockedReason(),
        };

        if ($reason !== null) {
            return $reason;
        }

        $supplier->forceFill(['next_scan_at' => now(), 'scan_requested_at' => now()])->save();

        return null;
    }

    /**
     * With `$withDetails`, a dry run also opens each product's own page, as
     * the recipe's `details` says, and adds `supplier_title` and
     * `supplier_description` to every item. That takes minutes per page of
     * products, so it is for exports only, never the scheduled scans.
     *
     * `truncated` is true when the bot was not read in full: a message cap
     * was hit or a button vanished mid-scan, so the items are a subset.
     *
     * @return array{ok: bool, error_code: string|null, error: string|null, items: list<array{key: string, name: string, cost_credits: string|null, in_stock: bool, supplier_title?: string|null, supplier_description?: string|null}>, updated: int, out_of_stock: int, batch_id: int|null, truncated?: bool}
     */
    public function scan(Supplier $supplier, bool $dryRun = false, bool $withDetails = false): array
    {
        $withDetails = $withDetails && $dryRun;
        $outcome = ['ok' => false, 'error_code' => null, 'error' => null, 'items' => [], 'updated' => 0, 'out_of_stock' => 0, 'batch_id' => null];

        if (! $supplier->isScannable()) {
            return $this->fail($supplier, $outcome, 'NOT_CONFIGURED', 'Set the supplier bot username and a scan recipe first.', $dryRun);
        }

        if (($blocked = $this->blockedReason()) !== null) {
            return [...$outcome, 'error_code' => 'SCANNER_OFF', 'error' => $blocked];
        }

        // A real scan is shown running on the supplier page; dry runs belong
        // to exports, which track their own progress.
        if (! $dryRun) {
            $supplier->forceFill(['scan_started_at' => now()])->save();
        }

        $recipe = (array) $supplier->scan_recipe;
        $run = $this->process->run([
            'mode' => 'collect',
            'session' => $this->sessions->session(),
            'bot_username' => $supplier->telegram_bot_username,
            'recipe' => $recipe,
            'limits' => [
                'min_delay_ms' => (int) config('telegram.scanner.min_delay_ms'),
                'max_delay_ms' => (int) config('telegram.scanner.max_delay_ms'),
                'max_messages' => (int) config('telegram.scanner.max_messages'),
                'reply_wait_ms' => (int) config('telegram.scanner.reply_wait_ms'),
            ],
            'with_details' => $withDetails,
        ], $withDetails ? (int) config('telegram.scanner.details_timeout_seconds') : null);

        // Another run holds the account: nothing happened, so nothing is
        // recorded or alerted, and the supplier stays due for the next tick.
        if (! $run['ok'] && $run['error_code'] === ScannerProcess::BUSY) {
            if (! $dryRun) {
                $supplier->forceFill(['scan_started_at' => null])->save();
            }

            return [...$outcome, 'error_code' => ScannerProcess::BUSY, 'error' => $run['error']];
        }

        if (! $run['ok']) {
            return $this->fail($supplier, $outcome, (string) $run['error_code'], (string) $run['error'], $dryRun, $run['seconds']);
        }

        $messages = (array) ($run['result']['messages'] ?? []);
        $items = $this->parser->parse($recipe, $messages);
        $isTruncated = (bool) ($run['result']['truncated'] ?? false);

        if ($items === []) {
            return $this->fail($supplier, $outcome, 'RECIPE_MISMATCH', 'The recipe read no items from '.count($messages).' message(s). The supplier bot may have changed.', $dryRun);
        }

        if ($dryRun) {
            return [...$outcome, 'ok' => true, 'items' => $withDetails ? $this->parser->withDetails($recipe, $items, $messages) : $items, 'truncated' => $isTruncated];
        }

        $outcome = [...$outcome, 'ok' => true, 'items' => $items, 'truncated' => $isTruncated];

        $isFullCatalog = ! $isTruncated;
        $applied = $this->observations->apply($supplier, $items, $isFullCatalog, ImportBatchSource::Scan);

        $supplier->forceFill([
            'last_scanned_at' => now(),
            'next_scan_at' => $this->nextScanAt(),
            'last_scan_seconds' => $supplier->scan_started_at === null ? null : (int) $supplier->scan_started_at->diffInSeconds(now(), true),
            'scan_requested_at' => null,
            'scan_started_at' => null,
            'last_scan_error_code' => null,
            'last_scan_error' => null,
            'last_scan_error_at' => null,
        ])->save();

        if ($applied['stock_sync'] === StockSync::RestockOnly) {
            $this->notifier->send(
                BotReply::text('⚠️ Most linked items at '.e($supplier->name).' sold out in one scan. That looks more like a changed bot than an empty shop, so nothing was marked out of stock automatically. Check the recipe, then act on the sell-out alerts.'),
                'scanner:'.$supplier->id.':mass-sell-out',
            );
        }

        return [...$outcome, 'updated' => $applied['updated'], 'out_of_stock' => $applied['out_of_stock'], 'batch_id' => $applied['batch']?->id];
    }

    /**
     * @param  array{ok: bool, error_code: string|null, error: string|null, items: list<array{key: string, name: string, cost_credits: string|null, in_stock: bool}>, updated: int, out_of_stock: int, batch_id: int|null}  $outcome
     * @return array{ok: bool, error_code: string|null, error: string|null, items: list<array{key: string, name: string, cost_credits: string|null, in_stock: bool}>, updated: int, out_of_stock: int, batch_id: int|null}
     */
    private function fail(Supplier $supplier, array $outcome, string $code, string $message, bool $dryRun, ?int $waitSeconds = null): array
    {
        $message = $this->withoutSupplierSecrets($supplier, $message);
        $outcome = [...$outcome, 'error_code' => $code, 'error' => $message];
        $isFloodWait = $code === 'FLOOD_WAIT';
        $isAccountProblem = in_array($code, ['SESSION_INVALID', 'ACCOUNT_BANNED'], true);

        // A dry run changes nothing about the supplier's scan record, but
        // Telegram's answer is about the scanner account, not the run: a
        // flood wait or a dead session must stop every later scan, dry or not.
        if ($dryRun && ! $isFloodWait && ! $isAccountProblem) {
            return $outcome;
        }

        if ($dryRun) {
            if ($isFloodWait) {
                $supplier->forceFill(['scan_paused_until' => now()->addSeconds(($waitSeconds ?? 0) + 60)])->save();
            }
        } else {
            $supplier->forceFill([
                'next_scan_at' => $this->nextScanAt(),
                'scan_requested_at' => null,
                'scan_started_at' => null,
                'scan_paused_until' => $isFloodWait ? now()->addSeconds(($waitSeconds ?? 0) + 60) : $supplier->scan_paused_until,
                'last_scan_error_code' => mb_substr($code, 0, 40),
                'last_scan_error' => mb_substr($message, 0, 500),
                'last_scan_error_at' => now(),
            ])->save();
        }

        if ($isAccountProblem) {
            $this->sessions->disable($code === 'ACCOUNT_BANNED'
                ? 'The scanner account was banned or deactivated by Telegram. Scanning is off; log in with another account.'
                : 'The scanner session expired. Run `php artisan telegram:scanner-login`.');
        }

        $this->notifier->send(
            BotReply::text(($isAccountProblem ? '🚨 ' : '⚠️ ').($dryRun ? 'Dry-run scan' : 'Scan').' of '.e($supplier->name).' failed ('.e($code).'): '.e($message)),
            $isAccountProblem ? 'scanner:account:'.$code : 'scanner:'.$supplier->id.':'.$code,
        );

        return $outcome;
    }

    /**
     * The bot username and the scan recipe are stored encrypted, but Telegram's
     * errors and the scanner's own can quote them. The error is saved in plain
     * text and sent to the admin bot, so every such value is masked first.
     */
    private function withoutSupplierSecrets(Supplier $supplier, string $message): string
    {
        $username = ltrim((string) $supplier->telegram_bot_username, '@');
        $secrets = [$username];

        $recipe = $supplier->scan_recipe ?? [];
        // These hold one of a few fixed words ("message", "buttons", "name"…),
        // not anything about the supplier; masking them would garble messages
        // such as "read no items from 3 message(s)".
        unset($recipe['extract']['scope'], $recipe['extract']['key']);
        array_walk_recursive($recipe, function (mixed $value) use (&$secrets): void {
            $secrets[] = (string) $value;
        });

        // Short values such as "1" or "line" are too common to be telling, and
        // masking them would garble the rest of the message.
        $secrets = array_filter(array_unique($secrets), fn (string $secret): bool => mb_strlen($secret) >= 4);
        usort($secrets, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return str_ireplace($secrets, '[hidden]', $message);
    }

    private function nextScanAt(): CarbonInterface
    {
        $jitter = (int) config('telegram.scanner.jitter_minutes');

        return now()->addMinutes((int) config('telegram.scanner.interval_minutes') + random_int(-$jitter, $jitter));
    }
}
