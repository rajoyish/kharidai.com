<?php

namespace App\Console\Commands;

use App\Services\CatalogImport\ImportBatchSchema;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

#[Signature('suppliers:validate-batch {file : Path to the enriched JSON file}')]
#[Description('Validate a supplier import file against the admin upload rules without creating a batch.')]
class ValidateSupplierBatch extends Command
{
    public function handle(ImportBatchSchema $schema): int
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

        $data = json_decode((string) file_get_contents($path), true);

        if (! is_array($data)) {
            $this->components->error('The file is not valid JSON.');

            return self::FAILURE;
        }

        try {
            $validated = $schema->validate($data);
        } catch (ValidationException $exception) {
            foreach ($exception->validator->errors()->all() as $error) {
                $this->components->error($error);
            }

            return self::FAILURE;
        }

        $this->components->info(count($validated['items']).' items passed the admin import validation.');

        $soldOut = count(array_filter($validated['items'], fn (array $item): bool => ! $item['in_stock']));

        if ($soldOut > 0) {
            $this->components->warn($soldOut.' '.Str::plural('item', $soldOut).' '.($soldOut === 1 ? 'is' : 'are').' sold out: '.($soldOut === 1 ? 'it only updates an offer' : 'they only update offers').' already linked to the catalog and never '.($soldOut === 1 ? 'becomes a new product or variant' : 'become new products or variants').'.');
        }

        return self::SUCCESS;
    }
}
