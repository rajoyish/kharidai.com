<?php

namespace App\Console\Commands;

use App\Models\Supplier;
use App\Services\CatalogImport\ImportBatchSchema;
use App\Services\CatalogImport\ImportFileCheck;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * The same check as "Check file" in Admin → Imports (see ImportFileCheck).
 */
#[Signature('suppliers:validate-batch {file : Path to the enriched JSON file} {--supplier= : Supplier id: also warn about keys that supplier is not known to list}')]
#[Description('Validate a supplier import file against the admin upload rules without creating a batch.')]
class ValidateSupplierBatch extends Command
{
    public function handle(ImportFileCheck $checker): int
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

        return self::SUCCESS;
    }
}
