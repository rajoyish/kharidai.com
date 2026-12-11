<?php

namespace App\Services\CatalogImport;

use App\Enums\ImportItemKind;
use App\Enums\ImportItemStatus;
use App\Enums\SupplierCatalogExportStatus;
use App\Models\ImportBatch;
use App\Models\ImportBatchItem;
use App\Models\Supplier;
use App\Models\SupplierCatalogExport;
use App\Models\User;
use App\Services\Telegram\Scanner\ScannerProcess;
use App\Services\Telegram\Scanner\ScanSupplier;
use Carbon\CarbonInterface;
use Throwable;

/**
 * Turns a supplier's catalog into an import file (schema version 1) for a
 * local agent to enrich. `suppliers:export-batch` and Admin → Imports both
 * build the file here.
 *
 * From the admin panel the scan cannot run inside the request: it takes
 * minutes, and it must never overlap the scheduled scanner, which uses the
 * same Telegram session. So the panel only records a request, and
 * `suppliers:scan --due` runs it under the scanner's own one-at-a-time lock
 * before any scheduled scan. The items it read are kept in the database, and
 * the download builds the file from them, so nothing is written to disk. A
 * request never clears the last good file: only a newer successful scan
 * replaces it.
 *
 * The scan is a dry run, so the catalog never changes, but Telegram's
 * account-safety answers still apply (see ScanSupplier::fail()).
 */
class SupplierBatchExporter
{
    /**
     * A running export older than this died with its process (the scanner
     * itself is stopped after telegram.scanner.details_timeout_seconds) and
     * can be asked for again.
     */
    public const STALE_AFTER_MINUTES = 130;

    /**
     * How often the scheduler runs `suppliers:scan --due`, which takes a
     * queued export first (routes/console.php: every five minutes).
     */
    public const SCAN_EVERY_MINUTES = 5;

    public function __construct(
        private readonly ScanSupplier $scanner,
        private readonly CreditTextSanitizer $sanitizer,
    ) {}

    /**
     * Ask for an export at the next scheduler run, replacing the supplier's
     * previous one.
     *
     * @return string|null Why the export cannot run, or null when it is queued.
     */
    public function request(Supplier $supplier, User $admin, bool $isFullCatalog): ?string
    {
        $current = SupplierCatalogExport::query()->where('supplier_id', $supplier->id)->first();

        $reason = match (true) {
            ! $supplier->isScannable() => 'Set the bot username and a scan recipe on the supplier page first.',
            $supplier->scan_paused_until?->isFuture() === true => 'Telegram paused scanning this supplier until '.$supplier->scan_paused_until->setTimezone(config('app.shop_timezone'))->format(config('app.shop_time_format')).'.',
            $current !== null && $current->status === SupplierCatalogExportStatus::Running && ! $this->isStale($current) => 'This supplier is being scanned for an export right now. Wait for it to finish.',
            default => $this->scanner->blockedReason(),
        };

        if ($reason !== null) {
            return $reason;
        }

        SupplierCatalogExport::query()->updateOrCreate(['supplier_id' => $supplier->id], [
            'requested_by' => $admin->id,
            'status' => SupplierCatalogExportStatus::Pending,
            'full_catalog' => $isFullCatalog,
            'error' => null,
            'requested_at' => now(),
            'started_at' => null,
            'finished_at' => null,
        ]);

        return null;
    }

    /**
     * The scheduler tick that picks up an export queued at this moment. A
     * regular scan still running then holds the export until it finishes.
     */
    public static function startsAt(CarbonInterface $requestedAt): CarbonInterface
    {
        return $requestedAt->copy()->addSecond()->ceilMinutes(self::SCAN_EVERY_MINUTES);
    }

    /**
     * Take the export waiting longest, after failing any that died mid-scan.
     *
     * Suppliers Telegram paused are passed over until the pause ends. The
     * claim is a conditional update, so two runs of `suppliers:scan --due`
     * (cron and a manual one) can never scan the same export twice.
     */
    public function claimNext(): ?SupplierCatalogExport
    {
        SupplierCatalogExport::query()
            ->where('status', SupplierCatalogExportStatus::Running)
            ->where('started_at', '<', now()->subMinutes(self::STALE_AFTER_MINUTES))
            ->update([
                'status' => SupplierCatalogExportStatus::Failed,
                'error' => 'The scan stopped before it finished. Export again.',
                'finished_at' => now(),
            ]);

        $candidates = SupplierCatalogExport::query()
            ->where('status', SupplierCatalogExportStatus::Pending)
            ->whereHas('supplier', fn ($query) => $query->where(fn ($query) => $query->whereNull('scan_paused_until')->orWhere('scan_paused_until', '<=', now())))
            ->oldest('requested_at')
            ->pluck('id');

        foreach ($candidates as $id) {
            $claimed = SupplierCatalogExport::query()
                ->whereKey($id)
                ->where('status', SupplierCatalogExportStatus::Pending)
                ->update(['status' => SupplierCatalogExportStatus::Running, 'started_at' => now()]);

            if ($claimed === 1) {
                return SupplierCatalogExport::query()->with('supplier')->findOrFail($id);
            }
        }

        return null;
    }

    /**
     * Read the supplier's bot without changing the catalog and keep what it
     * listed with a price. The export must have been claimed by claimNext().
     */
    public function run(SupplierCatalogExport $export): void
    {
        try {
            $outcome = $this->scanner->scan($export->supplier, dryRun: true, withDetails: true);
        } catch (Throwable $exception) {
            report($exception);
            $outcome = ['ok' => false, 'error_code' => 'ERROR', 'error' => 'The scan failed unexpectedly. See the application log.', 'items' => []];
        }

        if ($outcome['error_code'] === ScannerProcess::BUSY) {
            // Another run holds the scanner account: wait for the next tick.
            $export->update(['status' => SupplierCatalogExportStatus::Pending, 'started_at' => null]);

            return;
        }

        if (! $outcome['ok']) {
            $this->fail($export, "{$outcome['error_code']}: {$outcome['error']}");

            return;
        }

        $items = $this->priced($outcome['items']);

        if ($items === []) {
            $this->fail($export, 'The recipe read no items with a price.');

            return;
        }

        $export->update([
            'status' => SupplierCatalogExportStatus::Ready,
            'error' => null,
            'finished_at' => now(),
            // The estimate the next export's progress bar runs against.
            'last_run_seconds' => $export->started_at === null ? null : (int) $export->started_at->diffInSeconds(now(), true),
            'items' => $items,
            // A run that skipped part of the bot cannot speak for the whole catalog.
            'items_full_catalog' => $export->full_catalog && ! ($outcome['truncated'] ?? false),
            'unpriced_count' => count($outcome['items']) - count($items),
            'read_at' => now(),
        ]);
    }

    private function fail(SupplierCatalogExport $export, string $error): void
    {
        $export->update([
            'status' => SupplierCatalogExportStatus::Failed,
            'error' => mb_substr($error, 0, 500),
            'finished_at' => now(),
        ]);
    }

    /**
     * Items the bot listed without a price cannot be bought or priced, so
     * they are left out of the file.
     *
     * @template TItem of array{key: string, name: string, cost_credits: string|null, in_stock: bool}
     *
     * @param  list<TItem>  $items
     * @return list<TItem>
     */
    public function priced(array $items): array
    {
        return array_values(array_filter($items, fn (array $item): bool => $item['cost_credits'] !== null));
    }

    /**
     * The import file with a TODO in every field the agent must write. Keys
     * stay exactly as the scan read them: a later scan and the upload match
     * items by key, and `name` stays as the listing shows it, or the next scan
     * would see every item as renamed.
     *
     * `supplier_description` is the supplier's own product page, whole, for
     * the agent to write the description, hidden description and guide from.
     * Uploads ignore it. The full name from that page, when the recipe reads
     * one, starts `product.title`: listings often cut names short.
     *
     * @param  list<array{key: string, name: string, cost_credits: string, in_stock: bool, supplier_title?: string|null, supplier_description?: string|null}>  $items
     * @return array{schema_version: int, full_catalog: bool, categories: list<array{name: string, type: string|null}>, items: list<array<string, mixed>>}
     */
    public function file(array $items, bool $isFullCatalog): array
    {
        return [
            'schema_version' => ImportBatchSchema::VERSION,
            'full_catalog' => $isFullCatalog,
            // Categories the items need that a site may not have yet:
            // {"name": "…", "type": "digital"}. Created on approval.
            'categories' => [],
            'items' => array_map(function (array $item): array {
                $cleaned = $this->sanitizer->cleanAll($item);

                return [
                    'key' => $item['key'],
                    'name' => $cleaned['name'],
                    'cost_credits' => $cleaned['cost_credits'],
                    'in_stock' => $cleaned['in_stock'],
                    'supplier_description' => $cleaned['supplier_description'] ?? null,
                    'product' => [
                        'title' => $cleaned['supplier_title'] ?? $cleaned['name'],
                        'type' => 'digital',
                        'description' => ImportBatchSchema::DESCRIPTION_PLACEHOLDER,
                    ],
                    'variant' => [
                        'name' => $cleaned['name'],
                        'details' => null,
                        'hidden_description' => null,
                    ],
                    'guide' => null,
                ];
            }, $items),
        ];
    }

    /**
     * A batch's new items still waiting for review, shaped like export items
     * for file(). The supplier's product page comes from the latest export
     * when it read one: scans do not. Items without a price are left out,
     * as in an export.
     *
     * @return list<array{key: string, name: string, cost_credits: string, in_stock: bool, supplier_title: string|null, supplier_description: string|null}>
     */
    public function itemsOfBatch(ImportBatch $batch): array
    {
        $exported = collect(SupplierCatalogExport::query()->where('supplier_id', $batch->supplier_id)->first()->items ?? [])->keyBy('key');

        return $batch->items()
            ->where('kind', ImportItemKind::New)
            ->where('status', ImportItemStatus::Pending)
            ->orderBy('id')
            ->get()
            ->filter(fn (ImportBatchItem $item): bool => ($item->payload['cost_credits'] ?? null) !== null)
            ->map(fn (ImportBatchItem $item): array => [
                'key' => $item->supplier_item_key,
                'name' => (string) $item->payload['name'],
                'cost_credits' => (string) $item->payload['cost_credits'],
                'in_stock' => (bool) ($item->payload['in_stock'] ?? true),
                'supplier_title' => $exported[$item->supplier_item_key]['supplier_title'] ?? null,
                'supplier_description' => $exported[$item->supplier_item_key]['supplier_description'] ?? null,
            ])
            ->values()
            ->all();
    }

    /**
     * The file as the bytes written to disk or sent to the browser.
     *
     * @param  array<string, mixed>  $file
     */
    public function encode(array $file): string
    {
        return json_encode($file, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    private function isStale(SupplierCatalogExport $export): bool
    {
        return $export->status === SupplierCatalogExportStatus::Running
            && $export->started_at?->lt(now()->subMinutes(self::STALE_AFTER_MINUTES)) === true;
    }
}
