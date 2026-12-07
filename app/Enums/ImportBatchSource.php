<?php

namespace App\Enums;

/**
 * Where an import batch came from.
 */
enum ImportBatchSource: string
{
    /** A scheduled or on-demand scan of the supplier's bot. */
    case Scan = 'scan';

    /** A JSON file uploaded in the admin panel, usually written by a local agent. */
    case Upload = 'upload';

    /** Supplier bot messages the admin forwarded to the admin bot. */
    case Forward = 'forward';

    public function label(): string
    {
        return match ($this) {
            self::Scan => 'Scan',
            self::Upload => 'Upload',
            self::Forward => 'Forwarded messages',
        };
    }
}
