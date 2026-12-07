<?php

namespace App\Console\Commands;

use App\Models\Supplier;
use App\Services\CatalogImport\CreditTextSanitizer;
use App\Services\CatalogImport\ImportBatchSchema;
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
 * `suppliers:explore --output`.
 */
#[Signature('suppliers:export-batch {supplier : Supplier id} {output : Where to write the JSON file} {--from= : Read messages saved by suppliers:explore instead of scanning} {--partial : The file is not the whole catalog, so nothing is marked missing}')]
#[Description('Write a supplier catalog as an import file for review.')]
class ExportSupplierBatch extends Command
{
    public function handle(ScanSupplier $scanner, RecipeParser $parser, CreditTextSanitizer $sanitizer): int
    {
        $supplier = Supplier::query()->find($this->argument('supplier'));

        if ($supplier === null || $supplier->scan_recipe === null) {
            $this->components->error('That supplier has no scan recipe.');

            return self::FAILURE;
        }

        if (filled($this->option('from'))) {
            $messages = json_decode((string) @file_get_contents((string) $this->option('from')), true);
            $items = is_array($messages) ? $parser->parse((array) $supplier->scan_recipe, $messages) : [];
        } else {
            $outcome = $scanner->scan($supplier, dryRun: true);

            if (! $outcome['ok']) {
                $this->components->error("{$outcome['error_code']}: {$outcome['error']}");

                return self::FAILURE;
            }

            $items = $outcome['items'];
        }

        $items = array_values(array_filter($items, fn (array $item): bool => $item['cost_credits'] !== null));

        if ($items === []) {
            $this->components->error('The recipe read no items.');

            return self::FAILURE;
        }

        $file = [
            'schema_version' => ImportBatchSchema::VERSION,
            'full_catalog' => ! $this->option('partial'),
            'items' => array_map(fn (array $item): array => [
                'key' => $item['key'],
                'name' => $item['name'],
                'cost_credits' => $item['cost_credits'],
                'in_stock' => $item['in_stock'],
                'product' => [
                    'title' => $item['name'],
                    'type' => 'digital',
                    'description' => 'TODO: one paragraph for the product page. No coin names: say "credits".',
                ],
                'variant' => [
                    'name' => $item['name'],
                    'details' => null,
                    'hidden_description' => null,
                ],
                'guide' => null,
            ], array_map(fn (array $item): array => [...$sanitizer->cleanAll($item), 'key' => $item['key']], $items)),
        ];

        file_put_contents((string) $this->argument('output'), json_encode($file, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        $this->components->info(count($items)." items written to {$this->argument('output')}. Fill in the TODOs, then upload it in Admin → Imports.");

        return self::SUCCESS;
    }
}
