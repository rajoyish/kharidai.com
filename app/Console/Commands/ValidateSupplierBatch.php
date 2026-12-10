<?php

namespace App\Console\Commands;

use App\Enums\ImportBatchSource;
use App\Enums\ImportBatchStatus;
use App\Enums\ImportItemDecision;
use App\Enums\ImportItemKind;
use App\Models\ImportBatchItem;
use App\Models\Supplier;
use App\Services\CatalogImport\ImportBatchBuilder;
use App\Services\CatalogImport\ImportBatchSchema;
use App\Services\CatalogImport\ImportFileCheck;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The same check as "Check file" in Admin → Imports (see ImportFileCheck).
 *
 * With a supplier it also previews review: it uploads the file inside a
 * transaction that is always rolled back, so the waiting batches are
 * consolidated exactly as a real upload would (CatalogConsolidator), prints
 * the recommendation for each new item by product, and changes nothing.
 */
#[Signature('suppliers:validate-batch {file : Path to the enriched JSON file} {--supplier= : Supplier id: also warn about keys that supplier is not known to list}')]
#[Description('Validate a supplier import file against the admin upload rules without creating a batch.')]
class ValidateSupplierBatch extends Command
{
    public function handle(ImportFileCheck $checker, ImportBatchSchema $schema, ImportBatchBuilder $builder): int
    {
        $path = (string) $this->argument('file');

        if (! is_file($path) || ! is_readable($path)) {
            $this->components->error('The import file could not be read.');

            return self::FAILURE;
        }

        $size = filesize($path);

        if ($size === false || $size > ImportBatchSchema::MAX_UPLOAD_KB * 1024) {
            $this->components->error('The import file must be at most '.ImportBatchSchema::MAX_UPLOAD_KB.' KB.');

            return self::FAILURE;
        }

        $supplier = null;

        if (filled($this->option('supplier'))) {
            $supplier = Supplier::query()->find($this->option('supplier'));

            if ($supplier === null) {
                $this->components->error('No supplier has that id.');

                return self::FAILURE;
            }
        }

        try {
            $data = $checker->decode((string) file_get_contents($path));
        } catch (ValidationException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $report = $checker->check($data, $supplier);

        if (! $report['passed']) {
            foreach ($report['errors'] as $group) {
                foreach ($group['messages'] as $message) {
                    $this->components->error($message);
                }
            }

            return self::FAILURE;
        }

        $this->components->info($report['items_count'].' items passed the admin import validation.');

        foreach ($report['warnings'] as $warning) {
            $this->components->warn($warning);
        }

        if ($supplier !== null) {
            $this->previewReview($supplier, $schema->validate($data), $builder);
        }

        return self::SUCCESS;
    }

    /**
     * Show what review will recommend for this file's new items, alongside
     * every batch already waiting. Nothing is saved.
     *
     * @param  array{full_catalog: bool, items: list<array<string, mixed>>}  $upload
     */
    private function previewReview(Supplier $supplier, array $upload, ImportBatchBuilder $builder): void
    {
        DB::beginTransaction();

        try {
            $result = $builder->build($supplier, ImportBatchSource::Upload, $upload['items'], null, $upload['full_catalog']);
            $keys = array_column($upload['items'], 'key');

            $items = ImportBatchItem::query()
                ->where('kind', ImportItemKind::New)
                ->whereIn('supplier_item_key', $keys)
                ->whereHas('batch', fn ($query) => $query->where('supplier_id', $supplier->id)->where('status', ImportBatchStatus::Pending))
                ->orderBy('id')
                ->get();
        } catch (Throwable $exception) {
            DB::rollBack();
            $this->components->warn('Review preview failed: '.$exception->getMessage());

            return;
        }

        DB::rollBack();

        $this->newLine();
        $this->components->info('Review preview: '.$result->message());

        foreach ($items->groupBy(fn (ImportBatchItem $item): string => (string) ($item->payload['product']['title'] ?? $item->payload['name'])) as $title => $group) {
            $this->components->twoColumnDetail("<options=bold>{$title}</>", $group->count().' '.str('item')->plural($group->count()));

            foreach ($group as $item) {
                $this->components->twoColumnDetail(
                    '  '.($item->payload['variant']['name'] ?? $item->payload['name']).' · '.rtrim(rtrim((string) $item->payload['cost_credits'], '0'), '.').' credits',
                    match (true) {
                        $item->decision === null => 'No decision',
                        $item->decision === ImportItemDecision::NewVariant && $item->target_product_id === null => "New variant of new product \"{$title}\"",
                        default => $item->decision->label(),
                    },
                );

                if (filled($item->payload['consolidation']['note'] ?? null)) {
                    $this->line('    <fg=gray>'.$item->payload['consolidation']['note'].'</>');
                }
            }
        }
    }
}
