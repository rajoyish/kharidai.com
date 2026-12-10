<?php

namespace App\Console\Commands;

use App\Enums\CatalogEnrichmentStatus;
use App\Services\CatalogImport\CatalogEnricher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Runs the AI enrichments queued from Admin → Imports, one at a time.
 *
 * The scheduler starts it in the background only while one is waiting, so an
 * idle minute costs one query rather than a PHP process. It is a CLI process,
 * so shared hosting's web request time limit does not apply; each request to
 * the model has its own timeout (config/enrichment.php).
 */
#[Signature('suppliers:enrich-batch')]
#[Description('Run the AI enrichments of supplier exports waiting in Admin → Imports.')]
class EnrichSupplierBatches extends Command
{
    public function handle(CatalogEnricher $enricher): int
    {
        @set_time_limit(0);

        $hasFailed = false;

        while (($run = $enricher->claimNext()) !== null) {
            $enricher->run($run);
            $run->refresh();

            if ($run->status === CatalogEnrichmentStatus::Failed) {
                $hasFailed = true;
                $this->components->error("{$run->supplier->name}: {$run->error}");

                continue;
            }

            $this->components->info("{$run->supplier->name}: {$run->items_total} items enriched".($run->passedCheck() ? '.' : ', with upload check errors to fix.'));
        }

        return $hasFailed ? self::FAILURE : self::SUCCESS;
    }
}
