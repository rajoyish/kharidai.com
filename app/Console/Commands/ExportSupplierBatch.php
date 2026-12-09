<?php

namespace App\Console\Commands;

use App\Models\Supplier;
use App\Services\CatalogImport\SupplierBatchExporter;
use App\Services\Telegram\Scanner\RecipeParser;
use App\Services\Telegram\Scanner\ScanSupplier;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Writes a supplier's catalog as an import file (schema version 1) for a
 * local agent to fill in: product titles, one-paragraph descriptions,
 * purchase-only instructions and guides. The finished file is uploaded in
 * Admin → Imports, where nothing is applied until approved.
 *
 * Items come from a live dry-run scan, or from messages saved earlier with
 * `suppliers:explore --output`. Admin → Imports exports the same file
 * without a terminal (see SupplierBatchExporter).
 */
#[Signature('suppliers:export-batch {supplier : Supplier id} {output : Where to write the JSON file} {--from= : Read messages saved by suppliers:explore instead of scanning} {--partial : The file is not the whole catalog, so nothing is marked missing}')]
#[Description('Write a supplier catalog as an import file for review.')]
class ExportSupplierBatch extends Command
{
    public function handle(ScanSupplier $scanner, RecipeParser $parser, SupplierBatchExporter $exporter): int
    {
        $supplier = Supplier::query()->find($this->argument('supplier'));

        if ($supplier === null || $supplier->scan_recipe === null) {
            $this->components->error('That supplier has no scan recipe.');

            return self::FAILURE;
        }

        if (filled($this->option('from'))) {
            $messages = json_decode((string) @file_get_contents((string) $this->option('from')), true);
            $recipe = (array) $supplier->scan_recipe;
            $items = is_array($messages) ? $parser->withDetails($recipe, $parser->parse($recipe, $messages), $messages) : [];
        } else {
            $outcome = $scanner->scan($supplier, dryRun: true, withDetails: true);

            if (! $outcome['ok']) {
                $this->components->error("{$outcome['error_code']}: {$outcome['error']}");

                return self::FAILURE;
            }

            $items = $outcome['items'];
        }

        $items = $exporter->priced($items);

        if ($items === []) {
            $this->components->error('The recipe read no items.');

            return self::FAILURE;
        }

        file_put_contents((string) $this->argument('output'), $exporter->encode($exporter->file($items, ! $this->option('partial'))));
        $this->components->info(count($items)." items written to {$this->argument('output')}. Fill in the TODOs, then upload it in Admin → Imports.");

        return self::SUCCESS;
    }
}
