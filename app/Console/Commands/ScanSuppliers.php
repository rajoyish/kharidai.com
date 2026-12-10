<?php

namespace App\Console\Commands;

use App\Enums\CatalogEnrichmentTrigger;
use App\Enums\SupplierCatalogExportStatus;
use App\Models\Supplier;
use App\Services\CatalogImport\CatalogEnricher;
use App\Services\CatalogImport\SupplierBatchExporter;
use App\Services\Telegram\Scanner\ScanSupplier;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Scans supplier bots for prices and stock.
 *
 * The scheduler runs `--due` every five minutes, which scans at most one
 * supplier per run, the one waiting longest: a scan can take minutes, and
 * shared hosting must never run several at once. A catalog export requested
 * in Admin → Imports is a scan too, so it takes that run's turn first.
 *
 * Both hand over to AI enrichment when it is set up: a finished export is
 * enriched as a whole, and new items a scan leaves waiting get a proposal.
 */
#[Signature('suppliers:scan {supplier? : Supplier id} {--due : Scan the supplier most overdue, if any} {--dry-run : Show what the scan reads without changing anything}')]
#[Description('Scan supplier Telegram bots for prices and stock.')]
class ScanSuppliers extends Command
{
    public function handle(ScanSupplier $scanner, SupplierBatchExporter $exporter, CatalogEnricher $enricher): int
    {
        if ($this->option('due')) {
            if (($export = $exporter->claimNext()) !== null) {
                $exporter->run($export);
                $this->components->info("{$export->supplier->name}: export ".$export->status->label().'.');

                // Step 2 follows on its own; when AI is off, the manual steps remain.
                if ($export->status === SupplierCatalogExportStatus::Ready) {
                    $enricher->request($export->supplier, $export->requester, CatalogEnrichmentTrigger::Export);
                }

                return self::SUCCESS;
            }

            if ($scanner->blockedReason() !== null) {
                return self::SUCCESS;
            }

            $supplier = $scanner->nextDue();

            if ($supplier === null) {
                return self::SUCCESS;
            }
        } else {
            $supplier = Supplier::query()->find($this->argument('supplier'));

            if ($supplier === null) {
                $this->components->error('Pass a supplier id, or --due.');

                return self::FAILURE;
            }
        }

        $outcome = $scanner->scan($supplier, (bool) $this->option('dry-run'));

        if (! $outcome['ok']) {
            $this->components->error("{$supplier->name}: {$outcome['error_code']}: {$outcome['error']}");

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->table(['Key', 'Name', 'Credits', 'In stock'], array_map(fn (array $item): array => [$item['key'], $item['name'], $item['cost_credits'] ?? '—', $item['in_stock'] ? 'yes' : 'no'], $outcome['items']));

            return self::SUCCESS;
        }

        // New items, from this scan or forwarded since, get an AI proposal.
        $enricher->requestNewItems($supplier);

        $this->components->info(sprintf(
            '%s: %d items read, %d changed, %d now out of stock%s.',
            $supplier->name,
            count($outcome['items']),
            $outcome['updated'],
            $outcome['out_of_stock'],
            $outcome['batch_id'] !== null ? ", batch #{$outcome['batch_id']} to review" : '',
        ));

        return self::SUCCESS;
    }
}
