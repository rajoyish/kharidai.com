<?php

namespace App\Services\CatalogImport;

use App\Models\ImportBatch;

/**
 * What building an import batch did: the new batch, if any, plus the items
 * that went elsewhere so the admin is told instead of losing them silently.
 */
final readonly class ImportBuildResult
{
    /**
     * @param  ImportBatch|null  $batch  The new batch, or null when nothing needed a new review.
     * @param  int  $refreshedCount  New items already waiting in an earlier batch whose proposal this import updated.
     * @param  list<string>  $heldKeys  Keys already waiting in an earlier batch as a change or a disappearance, left as they are.
     * @param  list<string>  $ignoredKeys  Keys an admin skipped before, left out because ignored items were not included.
     * @param  list<string>  $soldOutKeys  Keys not yet in the catalog that are sold out at the supplier, left out until they are back in stock.
     */
    public function __construct(
        public ?ImportBatch $batch,
        public int $refreshedCount = 0,
        public array $heldKeys = [],
        public array $ignoredKeys = [],
        public array $soldOutKeys = [],
    ) {}
}
