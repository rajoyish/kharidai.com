<?php

namespace App\Enums;

/**
 * What started an AI enrichment run.
 */
enum CatalogEnrichmentTrigger: string
{
    /** An admin asked for it in Admin → Imports. */
    case Manual = 'manual';

    /** A catalog export (step 1) finished. */
    case Export = 'export';

    /** A scan found items that wait for review without a proposal. */
    case NewItems = 'new_items';

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'Asked for by an admin',
            self::Export => 'After the export',
            self::NewItems => 'New items from a scan',
        };
    }
}
